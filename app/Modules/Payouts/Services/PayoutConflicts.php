<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who may not move a doctor's money: the doctor, and anyone who works with that doctor at a clinic. The test is the relationship itself
 * (an ACTIVE clinic membership that covers a location where the doctor has an ACTIVE assignment), not a role or a permission, so a member
 * whose clinic role was revoked but whose membership row is still active stays excluded. Until clinic shares exist there is no direct gain,
 * but a person on both sides of a payout is the conflict maker-checker exists to prevent.
 */
final class PayoutConflicts
{
    public function involved(User $user, string $doctorProfileId): bool
    {
        if (DB::table('doctor_profiles')->where('id', $doctorProfileId)->where('user_id', $user->id)->exists()) {
            return true;
        }

        return DB::table('clinic_members as m')
            ->join('clinic_locations as l', 'l.clinic_id', '=', 'm.clinic_id')
            ->join('doctor_clinic_assignments as a', 'a.clinic_location_id', '=', 'l.id')
            ->where('m.user_id', $user->id)->where('m.status', 'ACTIVE')
            ->whereRaw('(m.clinic_location_id IS NULL OR m.clinic_location_id = l.id)')
            ->where('a.doctor_profile_id', $doctorProfileId)->where('a.status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('a.effective_until')->orWhere('a.effective_until', '>', now()))
            ->exists();
    }

    /** 403 when the user is the doctor or works with the doctor at a clinic. */
    public function assertIndependent(User $user, string $doctorProfileId): void
    {
        abort_if($this->involved($user, $doctorProfileId), 403, 'You cannot act on payouts for a doctor you are, or work with at a clinic.');
    }
}
