<?php

namespace App\Modules\Rbac\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Models\RoleGrantRequest;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Shared\Enums\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two-person grant of a sensitive role (HAG-87; sec-p6 M-1). One SUPER_ADMIN asks; the role is granted only when a different SUPER_ADMIN
 * approves within the expiry (72 hours). There is no bypass: with a single active SUPER_ADMIN a request stays pending until it expires.
 *
 * Every decision locks the request row first, so two decisions on one request cannot both win, and the grant, the audit row and the
 * notices are written in the decision's own transaction. The same rules are in PostgreSQL (role_grant_requests CHECKs), so a bug here cannot
 * record an approval by the requester or the grantee. The caller's authority (an active SUPER_ADMIN, MFA step-up, Idempotency-Key) is
 * checked by the route; this class checks who they are in relation to this request. Revoking a role is not here: it stays one step.
 */
final class RoleGrantRequests
{
    public function __construct(
        private readonly AssignsRoles $roles,
        private readonly RecordsAudit $audit,
        private readonly RoleGrantNotices $notices,
    ) {}

    public function request(User $actor, string $targetUserId, Role $role, string $reason): RoleGrantRequest
    {
        if (! $role->needsSecondApproval()) {
            throw RoleGrantRefused::field('role', 'role_not_gated', 'This role is granted directly, not by request.');
        }
        if ($actor->id === $targetUserId) {
            throw RoleGrantRefused::field('user_id', 'own_account', 'You cannot request a role for your own account.');
        }

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $targetUserId, $role, $reason, $id) {
            // The grantee's row is the lock for requests about them: two requests for one person take turns.
            $target = User::query()->whereKey($targetUserId)->lockForUpdate()->first() ?? throw RoleGrantRefused::notFound('user');
            if ($target->status !== UserStatus::Active) {
                throw RoleGrantRefused::field('user_id', 'target_not_active', 'Only an active account can be given this role.');
            }
            if ($target->hasRole($role->value)) {
                throw RoleGrantRefused::field('user_id', 'already_holds_role', 'This account already holds the role.');
            }
            // An old request that nobody decided is closed first, so it does not block a new one.
            RoleGrantRequest::query()->where('target_user_id', $target->id)->where('role', $role->value)->where('status', 'PENDING')
                ->where('expires_at', '<=', now())->lockForUpdate()->get()->each(fn (RoleGrantRequest $old) => $this->markExpired($old));
            if (RoleGrantRequest::query()->where('target_user_id', $target->id)->where('role', $role->value)->where('status', 'PENDING')->exists()) {
                throw new RoleGrantRefused('request_already_pending', 'A request for this account and role is already waiting for a second SUPER_ADMIN.', ErrorCode::InvalidStateTransition);
            }

            DB::table('role_grant_requests')->insert([
                'id' => $id, 'target_user_id' => $target->id, 'role' => $role->value, 'status' => 'PENDING', 'requested_by' => $actor->id,
                'request_reason' => $reason, 'expires_at' => now()->addHours((int) config('rbac.grant_requests.expiry_hours')), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('rbac.role_grant_requested', 'role_grant_request', $id, ['target_user_id' => $target->id, 'role' => $role->value, 'reason' => $reason]);

            /** @var list<string> $others */
            $others = User::role(Role::SuperAdmin->value)->where('status', UserStatus::Active->value)->where('users.id', '<>', $actor->id)->pluck('users.id')->all();
            $this->notices->requested($others, $id);
        });

        return RoleGrantRequest::query()->findOrFail($id);
    }

    /** A different SUPER_ADMIN approves: the role is granted now, in this transaction. */
    public function approve(string $id, User $actor, ?string $reason): RoleGrantRequest
    {
        $request = DB::transaction(function () use ($id, $actor, $reason) {
            $request = $this->lock($id);
            if ($request->requested_by === $actor->id) {
                throw RoleGrantRefused::forbidden('self_approval', 'You cannot approve a request you made. A different SUPER_ADMIN must approve it.');
            }
            if ($request->target_user_id === $actor->id) {
                throw RoleGrantRefused::forbidden('own_grant', 'You cannot approve a role for your own account.');
            }
            $this->assertOpen($request);
            $now = CarbonImmutable::now(); // read after the lock, once: the expiry test and `decided_at` use the same instant (PostgreSQL checks decided_at < expires_at)
            if ($this->closeIfExpired($request, $now)) {
                return null; // commit the expiry, then say so
            }

            // The person who asked must still be able to ask: a request left behind by a demoted or suspended account is not approved.
            $requester = User::query()->find($request->requested_by);
            if (! $requester instanceof User || $requester->status !== UserStatus::Active || ! $requester->hasRole(Role::SuperAdmin->value)) {
                throw new RoleGrantRefused('requester_not_eligible', 'The person who made this request can no longer ask for access. Reject it and make a new request.', ErrorCode::InvalidStateTransition);
            }
            $target = User::query()->whereKey($request->target_user_id)->lockForUpdate()->first();
            if (! $target instanceof User || $target->status !== UserStatus::Active) {
                throw new RoleGrantRefused('target_not_eligible', 'The account is no longer active. Reject this request.', ErrorCode::InvalidStateTransition);
            }

            DB::table('role_grant_requests')->where('id', $request->id)->update([
                'status' => 'APPROVED', 'decided_by' => $actor->id, 'decided_at' => $now, 'decision_reason' => $reason, 'updated_at' => $now,
            ]);
            $role = Role::from($request->role);
            $this->roles->assign($target, $role); // writes rbac.role_assigned
            $this->audit->record('rbac.role_grant_approved', 'role_grant_request', $request->id, [
                'target_user_id' => $target->id, 'role' => $role->value, 'requested_by' => $request->requested_by, 'reason' => $reason,
            ]);
            $this->notices->approved($target->id, $request->id);

            return $request;
        });

        return $request === null ? throw RoleGrantRefused::expired() : RoleGrantRequest::query()->findOrFail($id);
    }

    /** A different SUPER_ADMIN says no, with a reason. */
    public function reject(string $id, User $actor, string $reason): RoleGrantRequest
    {
        return $this->close($id, $actor, 'REJECTED', 'rbac.role_grant_rejected', $reason, function (RoleGrantRequest $request) use ($actor) {
            if ($request->requested_by === $actor->id) {
                throw RoleGrantRefused::forbidden('own_request', 'You made this request. Cancel it instead; another SUPER_ADMIN can reject it.');
            }
        });
    }

    /** The person who asked withdraws it, with a reason. */
    public function cancel(string $id, User $actor, string $reason): RoleGrantRequest
    {
        return $this->close($id, $actor, 'CANCELLED', 'rbac.role_grant_cancelled', $reason, function (RoleGrantRequest $request) use ($actor) {
            if ($request->requested_by !== $actor->id) {
                throw RoleGrantRefused::forbidden('not_requester', 'Only the person who made the request can cancel it. Another SUPER_ADMIN can reject it.');
            }
        });
    }

    /**
     * Closes every request nobody decided in time (the scheduler runs this every minute). A request is already unusable once it has
     * expired, whether or not this has run: every decision checks the time itself.
     *
     * @return int how many were closed
     */
    public function expireDue(int $limit = 200): int
    {
        return DB::transaction(function () use ($limit) {
            $due = RoleGrantRequest::query()->where('status', 'PENDING')->where('expires_at', '<=', now())->orderBy('expires_at')->limit($limit)
                ->lock('for update skip locked')->get();
            $due->each(fn (RoleGrantRequest $request) => $this->markExpired($request));

            return $due->count();
        });
    }

    /** @param callable(RoleGrantRequest): void $assertActor who may do this, checked before the status so the answer does not depend on timing */
    private function close(string $id, User $actor, string $status, string $action, string $reason, callable $assertActor): RoleGrantRequest
    {
        $closed = DB::transaction(function () use ($id, $actor, $status, $action, $reason, $assertActor) {
            $request = $this->lock($id);
            $assertActor($request);
            $this->assertOpen($request);
            $now = CarbonImmutable::now();
            if ($this->closeIfExpired($request, $now)) {
                return false;
            }
            DB::table('role_grant_requests')->where('id', $request->id)->update([
                'status' => $status, 'decided_by' => $actor->id, 'decided_at' => $now, 'decision_reason' => $reason, 'updated_at' => $now,
            ]);
            $this->audit->record($action, 'role_grant_request', $request->id, ['target_user_id' => $request->target_user_id, 'role' => $request->role, 'reason' => $reason]);

            return true;
        });

        return $closed ? RoleGrantRequest::query()->findOrFail($id) : throw RoleGrantRefused::expired();
    }

    private function lock(string $id): RoleGrantRequest
    {
        return RoleGrantRequest::query()->whereKey($id)->lockForUpdate()->first() ?? throw RoleGrantRefused::notFound();
    }

    private function assertOpen(RoleGrantRequest $request): void
    {
        if ($request->status !== 'PENDING') {
            throw RoleGrantRefused::decided($request->status);
        }
    }

    /** Expires the request when its time is up (at the expiry instant itself it is already expired). */
    private function closeIfExpired(RoleGrantRequest $request, CarbonImmutable $now): bool
    {
        if ($request->expires_at->greaterThan($now)) {
            return false;
        }
        $this->markExpired($request);

        return true;
    }

    private function markExpired(RoleGrantRequest $request): void
    {
        DB::table('role_grant_requests')->where('id', $request->id)->where('status', 'PENDING')->update(['status' => 'EXPIRED', 'decided_at' => now(), 'updated_at' => now()]);
        // The platform did this, not the person whose request or click found it.
        $this->audit->record('rbac.role_grant_expired', 'role_grant_request', $request->id, ['target_user_id' => $request->target_user_id, 'role' => $request->role], system: true);
    }
}
