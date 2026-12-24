<?php

namespace App\Modules\Clinics\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Enums\InvitationStatus;
use App\Modules\Clinics\Exceptions\InvalidInvitationState;
use App\Modules\Clinics\Jobs\NotifyClinicInvitee;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use App\Shared\Services\Fingerprint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invitations to a clinic's team (HAG-125), on the doctor assignment pattern: the clinic invites, the person accepts or declines, the clinic
 * can withdraw. An invitation goes to an address, not an account: inviting does the same work whether or not an account uses it, and the
 * owner of a verified address finds their invitations by its keyed hash. Every change is audited with ids and codes only.
 */
final class MemberInvitations
{
    public const LIFETIME_DAYS = 14;

    public function __construct(private readonly RecordsAudit $audit, private readonly AssignsRoles $roles, private readonly ClinicAccess $access) {}

    /**
     * @param  'EMAIL'|'MOBILE'  $type
     * @param  string  $address  normalised: a lower-case email or an E.164 mobile
     */
    public function invite(string $clinicId, ?string $locationId, Role $role, string $type, string $address, User $actor): ClinicMemberInvitation
    {
        $field = $type === 'EMAIL' ? 'email' : 'mobile';
        // A member at this exact scope is already on the list this caller sees. By mobile this does confirm a full number the list shows only
        // masked (a stated limit of HAG-125).
        $isMember = $this->membersAt($clinicId, $locationId)
            ->whereHas('user', fn (Builder $q) => $q->where($type === 'EMAIL' ? 'email' : 'mobile_e164', $address))->exists();
        if ($isMember) {
            throw ValidationException::withMessages([$field => ['This person is already a member here.']]);
        }
        $refusal = ValidationException::withMessages([$field => ['You have already invited this address here.']]);

        try {
            return DB::transaction(function () use ($clinicId, $locationId, $role, $type, $address, $actor, $refusal) {
                $same = ClinicMemberInvitation::where('clinic_id', $clinicId)->where('clinic_location_id', $locationId)
                    ->whereIn('contact_hash', self::hashes($type, $address))
                    ->whereIn('status', [InvitationStatus::Pending->value, InvitationStatus::Declined->value])->lockForUpdate()->get();
                foreach ($same as $old) {
                    // One whose sender has lost access can never be accepted, so it does not block a new one.
                    if ($old->isWaiting() && $this->senderLostAccess(new Collection([$old])) === []) {
                        throw $refusal;
                    }
                    $this->expire($old); // lapsed before the sweep ran, or dead
                }

                $invitation = new ClinicMemberInvitation;
                $invitation->forceFill([
                    'clinic_id' => $clinicId, 'clinic_location_id' => $locationId, 'member_role' => $role->value, 'contact_type' => $type,
                    'contact_hash' => self::hashes($type, $address)[0], 'contact_encrypted' => $address, 'status' => InvitationStatus::Pending,
                    'invited_by' => $actor->id, 'expires_at' => now()->addDays(self::LIFETIME_DAYS),
                ])->save();
                $this->audit->record('clinic.member_invited', 'clinic_member_invitation', $invitation->id, ['member_role' => $role->value], clinicId: $clinicId);
                // Queued for every address, so the request does the same work whether or not an account uses it.
                NotifyClinicInvitee::dispatch($invitation->id)->afterCommit();

                return $invitation;
            });
        } catch (UniqueConstraintViolationException) { // a simultaneous invitation won the race
            throw $refusal;
        }
    }

    public function accept(string $invitationId, User $user): ClinicMemberInvitation
    {
        return DB::transaction(function () use ($invitationId, $user) {
            // One accept at a time per person: two invitations accepted at once would both add the role or the membership.
            // Removing a member takes the same lock first. The row is re-read: the address may have changed since the request began.
            $user = $this->lockedUser($user->id);
            $invitation = $this->locked($invitationId);
            if (! $invitation->isOpen() || ! in_array($invitation->contact_hash, self::hashesOf($user), true)
                || $invitation->invited_by === $user->id || $this->senderLostAccess(new Collection([$invitation])) !== []
                || $this->removedSince($invitation, $user)) {
                throw InvalidInvitationState::closed();
            }

            $member = $this->membersAt($invitation->clinic_id, $invitation->clinic_location_id)->where('user_id', $user->id)->first();
            $added = $member === null;
            if ($member === null) {
                $this->roles->assign($user, Role::from($invitation->member_role));
                $member = new ClinicMember;
                $member->forceFill([
                    'clinic_id' => $invitation->clinic_id, 'clinic_location_id' => $invitation->clinic_location_id, 'user_id' => $user->id,
                    'member_role' => $invitation->member_role, 'status' => 'ACTIVE', 'invited_by' => $invitation->invited_by, 'joined_at' => now(),
                ])->save();
            }
            $this->close($invitation, InvitationStatus::Accepted, ['responded_by' => $user->id, 'clinic_member_id' => $member->id]);
            // The membership stands either way: with the cache away this only costs a later notice, so it is reported, not shown.
            DB::afterCommit(fn () => rescue(fn () => NotifyClinicInvitee::forgetNoticed($invitation->clinic_id, $user)));
            $this->audit->record('clinic.member_invitation_accepted', 'clinic_member_invitation', $invitation->id, clinicId: $invitation->clinic_id);
            if ($added) {
                $this->audit->record('clinic.member_added', 'clinic_member', $member->id, ['user_id' => $user->id, 'member_role' => $invitation->member_role], clinicId: $invitation->clinic_id);
            }

            // Not saved: already a member here, the person keeps the role they have, and the answer must say that one.
            return $invitation->forceFill(['member_role' => $member->member_role]);
        });
    }

    /**
     * Locks an account for a change of its memberships, so that accepting and removing happen one at a time per person. NO KEY UPDATE leaves
     * foreign-key checks against this user unblocked. Call inside a transaction.
     */
    public function lockedUser(string $userId): User
    {
        return User::withTrashed()->whereKey($userId)->lock('for no key update')->firstOrFail(); // a deleted account can still be removed from a clinic
    }

    /** The address is kept: to the clinic a declined invitation looks exactly like a waiting one. */
    public function decline(string $invitationId, User $user): ClinicMemberInvitation
    {
        return DB::transaction(function () use ($invitationId, $user) {
            $invitation = $this->locked($invitationId);
            if (! $invitation->isOpen()) {
                throw InvalidInvitationState::closed();
            }
            $invitation->forceFill(['status' => InvitationStatus::Declined, 'responded_by' => $user->id])->save();
            $this->audit->record('clinic.member_invitation_declined', 'clinic_member_invitation', $invitation->id, clinicId: $invitation->clinic_id);

            return $invitation;
        });
    }

    public function withdraw(ClinicMemberInvitation $invitation): ClinicMemberInvitation
    {
        return DB::transaction(function () use ($invitation) {
            $locked = $this->locked($invitation->id);
            if (! $locked->isWaiting()) {
                throw InvalidInvitationState::closed();
            }
            $this->close($locked, InvitationStatus::Withdrawn);
            $this->audit->record('clinic.member_invitation_withdrawn', 'clinic_member_invitation', $locked->id, clinicId: $locked->clinic_id);

            return $locked;
        });
    }

    /** Closes invitations past their lifetime and drops the stored address; returns how many. */
    public function expireDue(): int
    {
        $expired = 0;
        $due = ClinicMemberInvitation::whereIn('status', [InvitationStatus::Pending->value, InvitationStatus::Declined->value])->where('expires_at', '<=', now());
        foreach ($due->lazyById(200) as $row) {
            $expired += DB::transaction(function () use ($row) {
                $locked = $this->locked($row->id);
                $stillDue = in_array($locked->status, [InvitationStatus::Pending, InvitationStatus::Declined], true) && ! $locked->expires_at->isFuture();
                if ($stillDue) {
                    $this->expire($locked);
                }

                return $stillDue ? 1 : 0;
            });
        }

        return $expired;
    }

    /**
     * The stored hashes under which an address can be found: the current key first, then previous ones.
     *
     * @return list<string>
     */
    public static function hashes(string $type, string $address): array
    {
        return Fingerprint::allOf('clinic-invite:'.$type.':'.$address);
    }

    /**
     * The hashes of the addresses this account has proven are its own.
     *
     * @return list<string>
     */
    public static function hashesOf(User $user): array
    {
        return [
            ...($user->email !== null && $user->email_verified_at !== null ? self::hashes('EMAIL', mb_strtolower($user->email)) : []),
            ...($user->mobile_e164 !== null && $user->mobile_verified_at !== null ? self::hashes('MOBILE', $user->mobile_e164) : []),
        ];
    }

    /** @return Builder<ClinicMember> */
    private function membersAt(string $clinicId, ?string $locationId): Builder
    {
        return ClinicMember::query()->where('clinic_id', $clinicId)->where('clinic_location_id', $locationId)->where('status', 'ACTIVE');
    }

    /**
     * Leaves out of a person's list the invitations a later removal from that clinic has ended: the rule of removedSince(), as a filter. The
     * clinic's own list keeps them, or a new invitation being accepted would tell it that the address is the removed person's.
     *
     * @param  Builder<ClinicMemberInvitation>  $invitations
     * @return Builder<ClinicMemberInvitation>
     */
    public function withoutEndedByRemoval(Builder $invitations, User $user): Builder
    {
        return $invitations->whereNotExists(fn ($removal) => $removal->selectRaw('1')->from('clinic_members')
            ->whereColumn('clinic_members.clinic_id', 'clinic_member_invitations.clinic_id')->where('clinic_members.user_id', $user->id)
            ->whereColumn('clinic_members.removed_at', '>=', 'clinic_member_invitations.created_at'));
    }

    /** Removed from the clinic at or after the invitation was sent: it must not let them back in. */
    private function removedSince(ClinicMemberInvitation $invitation, User $user): bool
    {
        return ClinicMember::query()->where('clinic_id', $invitation->clinic_id)->where('user_id', $user->id)
            ->where('removed_at', '>=', $invitation->created_at)->exists();
    }

    /**
     * The invitations whose sender has since lost their access, or their account: they cannot let anyone in. A fixed number of queries
     * however many are asked about.
     *
     * @param  Collection<int, ClinicMemberInvitation>  $invitations
     * @return list<string> invitation ids
     */
    public function senderLostAccess(Collection $invitations): array
    {
        $invitations->load(['inviter.roles', 'inviter.permissions']);
        $lost = $checks = [];
        foreach ($invitations as $invitation) {
            $inviter = $invitation->inviter; // null once the account is deleted
            if ($inviter === null || ! $inviter->isActive()) {
                $lost[] = $invitation->id;

                continue;
            }
            $checks[$invitation->id] = [$inviter, $invitation->clinic_id, $invitation->clinic_location_id];
        }
        $allowed = $this->access->allowsEach('clinics.manage_staff', $checks);

        return [...$lost, ...array_keys(array_filter($allowed, fn (bool $may) => ! $may))];
    }

    private function locked(string $invitationId): ClinicMemberInvitation
    {
        return ClinicMemberInvitation::whereKey($invitationId)->lockForUpdate()->firstOrFail();
    }

    /** @param  array<string, string>  $with */
    private function close(ClinicMemberInvitation $invitation, InvitationStatus $status, array $with = []): void
    {
        $invitation->forceFill([...$with, 'status' => $status, 'contact_encrypted' => null, 'contact_hash' => null, 'closed_at' => now()])->save();
    }

    private function expire(ClinicMemberInvitation $invitation): void
    {
        $this->close($invitation, InvitationStatus::Expired);
        $this->audit->record('clinic.member_invitation_expired', 'clinic_member_invitation', $invitation->id, clinicId: $invitation->clinic_id, system: true);
    }
}
