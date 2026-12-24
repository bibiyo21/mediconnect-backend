<?php

namespace App\Modules\Clinics\Jobs;

use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Users\Contracts\Accounts;
use App\Shared\ValueObjects\PhoneNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Gives the invited person an in-app notice, when an account uses the address. Outside the request, so inviting takes the same time for a
 * known and an unknown address. Only the invitation id is queued.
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

        DB::transaction(fn () => $notifications->notify($user->id, 'clinics.member_invited', 'Clinic invitation',
            'A clinic invited you to join its team on MediConnect. Open the app to accept or decline.', ['invitation_id' => $invitation->id], push: false));
    }
}
