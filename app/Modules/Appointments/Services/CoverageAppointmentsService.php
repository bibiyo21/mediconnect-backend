<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\CoverageAppointments;
use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Users\Models\User;

final class CoverageAppointmentsService implements CoverageAppointments
{
    public function __construct(private readonly AppointmentNotices $notices, private readonly AppointmentAccess $access) {}

    public function lock(string $appointmentId): ?CoverageAppointment
    {
        $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();
        if ($appointment === null) {
            return null;
        }

        return new CoverageAppointment($appointment->id, $appointment->patient_profile_id, AppointmentStatus::from($appointment->status),
            $appointment->fee_amount, $appointment->starts_at, (string) $appointment->getAttribute('timezone'),
            (string) $appointment->getAttribute('booked_by_user_id'));
    }

    public function coverageNeedsAttention(string $appointmentId): void
    {
        $this->notices->needsAttention(Appointment::query()->whereKey($appointmentId)->firstOrFail());
    }

    public function walkInNeedsAttention(string $patientProfileId, string $entryId): void
    {
        $this->notices->walkInNeedsAttention($patientProfileId, $entryId);
    }

    public function mayActForPatient(User $user, string $patientProfileId): bool
    {
        return $this->access->mayActForPatient($user, $patientProfileId);
    }
}
