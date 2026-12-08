<?php

namespace App\Modules\Presence\Services;

use App\Modules\Presence\Contracts\CheckOutAbsence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CheckOutAbsenceService implements CheckOutAbsence
{
    public function stillAway(string $doctorProfileId, string $clinicLocationId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $timezone): bool
    {
        $sessions = fn () => DB::table('doctor_presence_sessions')->where('doctor_profile_id', $doctorProfileId)->where('clinic_location_id', $clinicLocationId);
        $startDay = $startsAt->setTimezone($timezone)->toDateString();

        $lastOut = $sessions()->whereNotNull('checked_out_at')->where('checked_out_at', '<', $endsAt)
            ->whereRaw("((CASE WHEN checked_out_method = 'SYSTEM' THEN checked_in_at ELSE checked_out_at END) AT TIME ZONE ?)::date >= ?", [$timezone, $startDay])
            ->max('checked_out_at');

        return $lastOut !== null && ! $sessions()->whereNull('checked_out_at')->where('checked_in_at', '>=', $lastOut)->exists();
    }
}
