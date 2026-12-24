<?php

namespace App\Modules\Clinics\Jobs;

use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Users\Contracts\Accounts;
use App\Modules\Users\Models\User;
use App\Shared\Services\Fingerprint;
use App\Shared\ValueObjects\PhoneNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Gives the invited person an in-app notice, when an account uses the address. Outside the request, so inviting takes the same time for a
 * known and an unknown address. Only the invitation id is queued.
 *
 * At most one notice per clinic and address in the lifetime of an invitation, so that inviting again after a "no" does not notify again. The
 * hash is erased from the row on close, so the mark is a keyed cache entry (Redis) that expires by itself and is cleared when the person
 * accepts. It is set after the notice is stored, so no notice is lost: a killed worker, two jobs at the same moment, a cleared cache or a new
 * application key cost one extra notice, nothing more.
 */
final class NotifyClinicInvitee implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $invitationId)
    {
        $this->onQueue('notifications');
    }

    public function handle(Accounts $accounts, SendsNotifications $notifications): void
    {
        $invitation = ClinicMemberInvitation::find($this->invitationId);
        if ($invitation === null || ! $invitation->isOpen()) {
            return;
        }
        $address = (string) $invitation->contact_encrypted;
        $user = $invitation->contact_type === 'EMAIL' ? $accounts->findByEmail($address) : $accounts->findByMobile(PhoneNumber::parse($address));
        if ($user === null || ! $user->isActive() || ! in_array($invitation->contact_hash, MemberInvitations::hashesOf($user), true)) {
            return;
        }

        $mark = self::mark($invitation->clinic_id, $invitation->contact_type, $address);
        if (Cache::has($mark)) {
            return;
        }
        DB::transaction(fn () => $notifications->notify($user->id, 'clinics.member_invited', 'Clinic invitation',
            'A clinic invited you to join its team on MediConnect. Open Clinic invitations to accept or decline.', ['invitation_id' => $invitation->id], push: false));
        Cache::put($mark, true, now()->addDays(MemberInvitations::LIFETIME_DAYS));
    }

    /** They joined, so a later invitation of this clinic is news again, at whichever of their proven addresses it arrives. */
    public static function forgetNoticed(string $clinicId, User $user): void
    {
        foreach (['EMAIL' => $user->email_verified_at !== null ? $user->email : null, 'MOBILE' => $user->mobile_verified_at !== null ? $user->mobile_e164 : null] as $type => $address) {
            if ($address !== null) {
                Cache::forget(self::mark($clinicId, $type, mb_strtolower($address)));
            }
        }
    }

    private static function mark(string $clinicId, string $type, string $address): string
    {
        return 'clinic-invite:noticed:'.Fingerprint::of('clinic-invite-notice:'.$clinicId.':'.$type.':'.$address);
    }
}
