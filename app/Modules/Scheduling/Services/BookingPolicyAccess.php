<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Users\Models\User;

/**
 * Who may see and change a clinic's booking settings (booking-fees-design.md section 8): an active member of the clinic whose role holds
 * `clinics.manage_booking_policy`, at the locations the membership covers. Membership only, so no global role passes. No membership is 404;
 * a member without the permission is 403.
 */
final class BookingPolicyAccess
{
    public const PERMISSION = 'clinics.manage_booking_policy';

    public function __construct(private readonly ClinicAccess $access) {}

    /** @return non-empty-list<string> the clinic's locations whose settings the user may manage */
    public function locations(User $user, string $clinicId): array
    {
        abort_unless(in_array($clinicId, $this->access->memberClinicIds($user), true), 404);
        $ofClinic = ClinicLocation::where('clinic_id', $clinicId)->orderBy('id')->pluck('id')->all();
        $locations = array_values(array_intersect($ofClinic, $this->access->memberLocationIds($user, self::PERMISSION)));
        abort_if($locations === [], 403, 'You do not have access to the booking settings of this clinic.');

        return $locations;
    }
}
