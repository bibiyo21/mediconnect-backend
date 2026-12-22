<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\CoverageAppointments;
use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;

final class CoverageAppointmentsService implements CoverageAppointments
{
    public function __construct(
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentNotices $notices,
        private readonly AppointmentAccess $access,
        private readonly BookableSlots $slots,
    ) {}

    public function lock(string $appointmentId): ?CoverageAppointment
    {
        $hold = AppointmentSlotReservation::query()->where('appointment_id', $appointmentId)->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->first();
        $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();
        if ($appointment === null) {
            return null;
        }

        return new CoverageAppointment($appointment->id, $appointment->patient_profile_id, AppointmentStatus::from($appointment->status),
            $appointment->fee_amount, $appointment->currency, $appointment->starts_at, $hold?->getAttribute('expires_at'));
    }

    public function confirmCovered(string $appointmentId, User $actor, string $actorType): void
    {
        $appointment = $this->find($appointmentId);
        $this->states->apply($appointment, AppointmentStatus::Confirmed, $actor, $actorType, 'COVERAGE_VERIFIED');
        $this->book($appointment);
        $this->notices->confirmed($appointment, 'Your appointment is confirmed.');
    }

    public function coverageNeedsAttention(string $appointmentId): void
    {
        $this->notices->needsAttention($this->find($appointmentId));
    }

    public function switchToSelfPay(string $appointmentId, User $actor): void
    {
        $appointment = $this->find($appointmentId);
        $free = $appointment->fee_amount === 0;
        $this->states->switchedToSelfPay($appointment, $actor, $free ? AppointmentStatus::Confirmed : AppointmentStatus::PendingPayment);
        if ($free) {
            $this->book($appointment);
            $this->notices->confirmed($appointment, 'Your appointment is confirmed.');

            return;
        }
        $minutes = $this->slots->holdMinutes($appointment->doctor_profile_id, $appointment->clinic_location_id, (string) $appointment->getAttribute('doctor_service_mode_id'));
        AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')
            ->update(['expires_at' => CarbonImmutable::now()->addMinutes($minutes)->min($appointment->starts_at), 'extended_count' => 0, 'updated_at' => now()]);
    }

    public function mayActForPatient(User $user, string $patientProfileId): bool
    {
        return $this->access->mayActForPatient($user, $patientProfileId);
    }

    private function find(string $appointmentId): Appointment
    {
        return Appointment::query()->whereKey($appointmentId)->lockForUpdate()->firstOrFail();
    }

    private function book(Appointment $appointment): void
    {
        AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')->update(['status' => 'CONVERTED', 'updated_at' => now()]);
        $slotId = $appointment->getAttribute('doctor_availability_slot_id');
        if (is_string($slotId)) {
            $this->slots->markBooked($slotId);
        }
    }
}
