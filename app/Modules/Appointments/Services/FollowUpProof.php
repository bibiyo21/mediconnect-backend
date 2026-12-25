<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Scheduling\DTOs\BookableSlot;

/**
 * The earlier visit that makes this one a follow-up under the clinic's rule (booking-fees-design.md section 5): a COMPLETED appointment of
 * the same patient profile with the same doctor, or at any location of the same clinic, that ended before the new start and, where the rule
 * names a period, not before the start of the day that many days earlier, in the clinic's time zone. Reads status, dates, doctor and clinic only. Walk-ins are not appointments, so they do
 * not count. A completed visit stays completed, so the answer can only appear between reading the terms and booking, never disappear.
 */
final class FollowUpProof
{
    /**
     * @param  array{followup_applies_to: string|null, followup_scope: string|null, followup_window_days: int|null}  $rules  of a REDUCED or WAIVED rule
     */
    public function find(string $patientProfileId, BookableSlot $slot, array $rules): ?string
    {
        if ($rules['followup_applies_to'] === 'FOLLOW_UP_SERVICES' && ! $slot->isFollowUp) {
            return null;
        }
        $visits = Appointment::query()->where('patient_profile_id', $patientProfileId)->where('status', AppointmentStatus::Completed->value)
            ->where('ends_at', '<=', $slot->startsAt);
        if ($rules['followup_window_days'] !== null) {
            // Whole days in the clinic's time zone, as the console words it: the whole of the first day counts (review book11 F-1).
            $visits->where('ends_at', '>=', $slot->startsAt->setTimezone($slot->timezone)->startOfDay()->subDays($rules['followup_window_days'])->utc());
        }
        match ($rules['followup_scope']) {
            'DOCTOR' => $visits->where('doctor_profile_id', $slot->doctorProfileId),
            'CLINIC' => $visits->whereIn('clinic_location_id', ClinicLocation::query()->select('id')
                ->where('clinic_id', ClinicLocation::query()->select('clinic_id')->whereKey($slot->clinicLocationId))),
            default => $visits->whereRaw('false'),
        };
        $id = $visits->orderByDesc('ends_at')->value('id');

        return is_string($id) ? $id : null;
    }
}
