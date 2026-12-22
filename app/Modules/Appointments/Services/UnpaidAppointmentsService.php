<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\UnpaidAppointments;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;

final class UnpaidAppointmentsService implements UnpaidAppointments
{
    public function __construct(private readonly AppointmentStateMachine $states, private readonly AppointmentNotices $notices) {}

    public function expire(array $appointmentIds): void
    {
        if ($appointmentIds === []) {
            return;
        }
        $due = Appointment::query()->whereIn('id', $appointmentIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($due as $appointment) {
            // Waiting for payment, or for coverage: either way the hold was the booking's time (D-10).
            if (! in_array($appointment->status, [AppointmentStatus::PendingPayment->value, AppointmentStatus::PendingConfirmation->value], true)) {
                continue;
            }
            $this->states->apply($appointment, AppointmentStatus::Expired, null, 'SYSTEM', 'HOLD_EXPIRED');
            $this->notices->expired($appointment);
        }
    }

    public function overlapsLive(string $doctorProfileId, string $startsAt, string $endsAt): bool
    {
        return Appointment::query()->where('doctor_profile_id', $doctorProfileId)
            ->whereIn('status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()))
            ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();
    }
}
