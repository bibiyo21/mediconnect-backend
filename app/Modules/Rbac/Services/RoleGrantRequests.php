<?php

namespace App\Modules\Rbac\Services;

use App\Modules\Audit\Contracts\ReadsAudit;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Authentication\Contracts\ResetsMfa;
use App\Modules\Notifications\Contracts\TerminatesRealtimeSessions;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Exceptions\RoleCombinationNotAllowed;
use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Models\RoleGrantRequest;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Shared\Database\DatabaseClock;
use App\Shared\Enums\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two-person change of a sensitive role (HAG-87; sec-p6 M-1; sec-financegrant H-1). One SUPER_ADMIN asks; the change is made only when a
 * different SUPER_ADMIN approves within the expiry (72 hours). GRANT covers FINANCE_OFFICER and SUPER_ADMIN; REVOKE covers SUPER_ADMIN
 * (removing FINANCE_OFFICER stays one step in PUT /admin/users/{id}/roles). There is no bypass: with a single active SUPER_ADMIN a request
 * stays pending until it expires; the first two SUPER_ADMINs come from the shell (rbac:bootstrap-super-admin).
 *
 * Locks are always taken in one order, the grantee's user row first and then the request row, so a decision and a new request about the same
 * person cannot deadlock (sec-financegrant L-1). Time comes from the database clock (L-2). The change, the audit row and the notices are written
 * in the decision's own transaction. The same rules are in PostgreSQL (role_grant_requests CHECKs, the role combination trigger), so a bug here
 * cannot record an approval by the requester or the grantee, or give one account SUPER_ADMIN and FINANCE_OFFICER. The caller's authority (an
 * active SUPER_ADMIN, MFA step-up, Idempotency-Key) is checked by the route; this class checks who they are in relation to this request.
 */
final class RoleGrantRequests
{
    public const GRANT = 'GRANT';

    public const REVOKE = 'REVOKE';

    /** Reset of the two-step sign-in of a FINANCE_OFFICER or SUPER_ADMIN account; `role` names the role that makes it two-person. */
    public const MFA_RESET = 'MFA_RESET';

    /**
     * Takes turns with other locks of the account (a sign-in too), but lets rows that only point at it be written: a second factor being
     * checked holds the factor row and writes its security event, and a reset then wants that factor row (deadlock with FOR UPDATE).
     */
    private const ACCOUNT_LOCK = 'for no key update';

    public function __construct(
        private readonly RoleAssignment $roles,
        private readonly RecordsAudit $audit,
        private readonly ReadsAudit $history,
        private readonly RoleGrantNotices $notices,
        private readonly TerminatesRealtimeSessions $realtime,
        private readonly DatabaseClock $clock,
        private readonly ResetsMfa $mfa,
    ) {}

    /**
     * A staff member lost their two-step sign-in (6P-4). Reset at once, except for an account holding, or recently holding, a role that
     * needs a second SUPER_ADMIN: then this only makes the request, and the approval resets.
     *
     * @return RoleGrantRequest|null the waiting request; null when the reset was done now
     */
    public function resetMfa(User $actor, string $targetUserId, string $reason): ?RoleGrantRequest
    {
        if ($actor->id === $targetUserId) {
            throw RoleGrantRefused::field('user_id', 'own_account', 'You cannot reset your own two-step verification.');
        }

        return DB::transaction(function () use ($actor, $targetUserId, $reason) {
            // Locked: a role grant for this account takes the same row, so the account cannot become gated while it is reset.
            $target = User::query()->whereKey($targetUserId)->lock(self::ACCOUNT_LOCK)->first() ?? throw RoleGrantRefused::notFound('user');
            $roles = $target->getRoleNames()->map(fn (string $name) => Role::from($name));
            // Roles are read before the audit log: a removal and its audit row commit together, so one of the two always shows it.
            $gated = $roles->first(fn (Role $role) => $role->needsSecondApproval())
                ?? collect(Role::cases())->first(fn (Role $role) => $role->needsSecondApproval() && $this->lostRecently($target, $role));
            if ($gated === null && $roles->reject(fn (Role $role) => $role === Role::Patient)->isEmpty()) {
                throw RoleGrantRefused::field('user_id', 'not_staff', 'Only a staff account can be reset here.');
            }
            if ($gated !== null) {
                return $this->request($actor, $targetUserId, $gated, $reason, self::MFA_RESET);
            }
            $this->applyMfaReset($target, ['requested_by' => $actor->id, 'reason' => $reason]);

            return null;
        });
    }

    /** @param array<string, mixed> $audit */
    private function applyMfaReset(User $target, array $audit): void
    {
        if (! $this->mfa->isEnrolled($target)) {
            throw new RoleGrantRefused('mfa_not_enrolled', 'This account has no two-step verification to reset.', ErrorCode::InvalidStateTransition);
        }
        $this->mfa->reset($target);
        $this->audit->record('user.mfa_reset', 'user', $target->id, $audit);
        $this->notices->mfaReset($target->id, $this->activeSuperAdmins(except: [$target->id]));
    }

    public function request(User $actor, string $targetUserId, Role $role, string $reason, string $action = self::GRANT): RoleGrantRequest
    {
        if ($action !== self::REVOKE && ! $role->needsSecondApproval()) {
            throw RoleGrantRefused::field('role', 'role_not_gated', 'This role is granted directly, not by request.');
        }
        if ($action === self::REVOKE && ! $role->needsSecondApprovalToRevoke()) {
            throw RoleGrantRefused::field('action', 'revoke_not_gated', 'This role is removed directly in PUT /admin/users/{id}/roles, not by request.');
        }
        if ($actor->id === $targetUserId) {
            throw RoleGrantRefused::field('user_id', 'own_account', 'You cannot request a role change for your own account.');
        }

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $targetUserId, $role, $reason, $action, $id) {
            // The grantee's row is the lock for requests about them: two requests for one person take turns.
            $target = User::query()->whereKey($targetUserId)->lock(self::ACCOUNT_LOCK)->first() ?? throw RoleGrantRefused::notFound('user');
            $now = $this->clock->now();
            if ($action === self::GRANT) {
                if ($target->status !== UserStatus::Active) {
                    throw RoleGrantRefused::field('user_id', 'target_not_active', 'Only an active account can be given this role.');
                }
                if ($target->hasRole($role->value)) {
                    throw RoleGrantRefused::field('user_id', 'already_holds_role', 'This account already holds the role.');
                }
                $this->assertCombinable($target, $role); // M-2: refused now, not only at approval
            } elseif (! $target->hasRole($role->value) && ! ($action === self::MFA_RESET && $this->lostRecently($target, $role))) {
                throw RoleGrantRefused::field('user_id', 'does_not_hold_role', 'This account does not hold the role.');
            } elseif ($action === self::MFA_RESET && ! $this->mfa->isEnrolled($target)) {
                throw new RoleGrantRefused('mfa_not_enrolled', 'This account has no two-step verification to reset.', ErrorCode::InvalidStateTransition);
            }
            // An old request that nobody decided is closed first, so it does not block a new one. The user row is already locked (L-1 order).
            RoleGrantRequest::query()->where('target_user_id', $target->id)->where('role', $role->value)->where('action', $action)->where('status', 'PENDING')
                ->where('expires_at', '<=', $now)->lockForUpdate()->get()->each(fn (RoleGrantRequest $old) => $this->markExpired($old, $now));
            if (RoleGrantRequest::query()->where('target_user_id', $target->id)->where('role', $role->value)->where('action', $action)->where('status', 'PENDING')->exists()) {
                throw new RoleGrantRefused('request_already_pending', 'A request for this account and role is already waiting for a second SUPER_ADMIN.', ErrorCode::InvalidStateTransition);
            }

            DB::table('role_grant_requests')->insert([
                'id' => $id, 'target_user_id' => $target->id, 'role' => $role->value, 'action' => $action, 'status' => 'PENDING', 'requested_by' => $actor->id,
                'request_reason' => $reason, 'expires_at' => $now->addHours((int) config('rbac.grant_requests.expiry_hours')), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record('rbac.role_grant_requested', 'role_grant_request', $id, ['target_user_id' => $target->id, 'role' => $role->value, 'action' => $action, 'reason' => $reason]);

            $this->notices->requested($this->activeSuperAdmins(except: [$actor->id]), $id);
            if ($action === self::MFA_RESET) {
                $this->notices->mfaResetRequested($target->id); // the owner of the account can object before it happens (6P-4 n-4)
            }
        });

        return RoleGrantRequest::query()->findOrFail($id);
    }

    /** A different SUPER_ADMIN approves: the role is granted (or removed) now, in this transaction. */
    public function approve(string $id, User $actor, ?string $reason): RoleGrantRequest
    {
        // The grantee never changes on a request (terms_fixed trigger), so it can be read before any lock to take the locks in order.
        $targetId = RoleGrantRequest::query()->whereKey($id)->value('target_user_id') ?? throw RoleGrantRefused::notFound();

        $request = DB::transaction(function () use ($id, $targetId, $actor, $reason) {
            $target = User::query()->whereKey($targetId)->lock(self::ACCOUNT_LOCK)->first();
            $request = $this->lock($id);
            if ($request->requested_by === $actor->id) {
                throw RoleGrantRefused::forbidden('self_approval', 'You cannot approve a request you made. A different SUPER_ADMIN must approve it.');
            }
            if ($request->target_user_id === $actor->id) {
                throw RoleGrantRefused::forbidden('own_grant', 'You cannot approve a role change for your own account.');
            }
            $this->assertOpen($request);
            $now = $this->clock->now(); // read after the locks, once: the expiry test and `decided_at` use the same instant (PostgreSQL checks decided_at < expires_at)
            if ($this->closeIfExpired($request, $now)) {
                return null; // commit the expiry, then say so
            }

            // The person who asked must still be able to ask: a request left behind by a demoted or suspended account is not approved.
            $requester = User::query()->find($request->requested_by);
            if (! $requester instanceof User || $requester->status !== UserStatus::Active || ! $requester->hasRole(Role::SuperAdmin->value)) {
                throw new RoleGrantRefused('requester_not_eligible', 'The person who made this request can no longer ask for access. Reject it and make a new request.', ErrorCode::InvalidStateTransition);
            }
            $role = Role::from($request->role);
            $revoke = $request->action === self::REVOKE;
            $reset = $request->action === self::MFA_RESET;
            $eligible = $target instanceof User && match (true) {
                $revoke => $target->hasRole($role->value),
                $reset => $target->hasRole($role->value) || $this->lostRecently($target, $role),
                default => $target->status === UserStatus::Active,
            };
            if (! $eligible) {
                throw new RoleGrantRefused('target_not_eligible', $revoke || $reset ? 'The account no longer holds the role. Reject this request.' : 'The account is no longer active. Reject this request.', ErrorCode::InvalidStateTransition);
            }

            DB::table('role_grant_requests')->where('id', $request->id)->update([
                'status' => 'APPROVED', 'decided_by' => $actor->id, 'decided_at' => $now, 'decision_reason' => $reason, 'updated_at' => $now,
            ]);
            if ($reset) {
                $this->applyMfaReset($target, ['requested_by' => $request->requested_by, 'approved_by' => $actor->id, 'reason' => $request->request_reason]);
            } elseif ($revoke) {
                $this->roles->revokeApproved($target, $role); // writes rbac.role_revoked
                $this->realtime->terminateForUser($target->id, 'role_removed'); // a lost role must not keep its channels
            } else {
                $this->roles->assignApproved($target, $role); // writes rbac.role_assigned; the combination trigger refuses SUPER_ADMIN + FINANCE_OFFICER
            }
            $this->audit->record('rbac.role_grant_approved', 'role_grant_request', $request->id, [
                'target_user_id' => $target->id, 'role' => $role->value, 'action' => $request->action, 'requested_by' => $request->requested_by, 'reason' => $reason,
            ]);
            // M-1: the grantee and every active SUPER_ADMIN learn that a privileged change was approved, so silent collusion becomes visible.
            if (! $reset) { // a reset sends its own notices
                $this->notices->approved($target->id, $request->id);
                $this->notices->approvedToAdmins($this->activeSuperAdmins(except: [$target->id]), $request->id);
            }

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
            $now = $this->clock->now();
            $due = RoleGrantRequest::query()->where('status', 'PENDING')->where('expires_at', '<=', $now)->orderBy('expires_at')->limit($limit)
                ->lock('for update skip locked')->get();
            $due->each(fn (RoleGrantRequest $request) => $this->markExpired($request, $now));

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
            $now = $this->clock->now();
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

    /** The role was removed from this account so recently that resetting its two-step sign-in still needs two people (6P-4 m-2). */
    private function lostRecently(User $target, Role $role): bool
    {
        $at = $this->history->lastAt('rbac.role_revoked', 'user', $target->id, $role->value);

        return $at !== null && $at->greaterThan($this->clock->now()->subDays((int) config('rbac.mfa_reset.lost_role_days')));
    }

    /** Expires the request when its time is up (at the expiry instant itself it is already expired). */
    private function closeIfExpired(RoleGrantRequest $request, CarbonImmutable $now): bool
    {
        if ($request->expires_at->greaterThan($now)) {
            return false;
        }
        $this->markExpired($request, $now);

        return true;
    }

    private function markExpired(RoleGrantRequest $request, CarbonImmutable $now): void
    {
        DB::table('role_grant_requests')->where('id', $request->id)->where('status', 'PENDING')->update(['status' => 'EXPIRED', 'decided_at' => $now, 'updated_at' => $now]);
        // The platform did this, not the person whose request or click found it.
        $this->audit->record('rbac.role_grant_expired', 'role_grant_request', $request->id, ['target_user_id' => $request->target_user_id, 'role' => $request->role], system: true);
    }

    /** sec-financegrant M-2: the request is refused at once when the grant could never be approved (SUPER_ADMIN with FINANCE_OFFICER, D-32). */
    private function assertCombinable(User $target, Role $role): void
    {
        foreach ($role->incompatibleWith() as $incompatible) {
            if ($target->hasRole($incompatible->value)) {
                throw RoleCombinationNotAllowed::between($role, $incompatible);
            }
        }
    }

    /**
     * @param  list<string>  $except
     * @return list<string>
     */
    private function activeSuperAdmins(array $except): array
    {
        /** @var list<string> */
        return User::role(Role::SuperAdmin->value)->where('status', UserStatus::Active->value)->whereNotIn('users.id', $except)->pluck('users.id')->all();
    }
}
