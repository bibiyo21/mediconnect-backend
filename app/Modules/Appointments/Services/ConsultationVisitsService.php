<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\ConsultationVisits;
use App\Modules\Appointments\DTOs\VisitState;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

final class ConsultationVisitsService implements ConsultationVisits
{
    public function __construct(private readonly AppointmentStateMachine $states, private readonly AppointmentNotices $notices) {}

    public function lock(string $appointmentId): VisitState
    {
        DB::table('appointment_slot_reservations')->where('appointment_id', $appointmentId)->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->get(['id']);
        $appointment = $this->locked($appointmentId);

        return new VisitState(AppointmentStatus::from($appointment->status), $appointment->starts_at, $appointment->ends_at);
    }

    public function started(string $appointmentId, User $actor): void
    {
        $this->states->apply($this->locked($appointmentId), AppointmentStatus::InProgress, $actor, 'DOCTOR');
    }

    public function interrupted(string $appointmentId, User $actor): void
    {
        $this->states->apply($this->locked($appointmentId), AppointmentStatus::Interrupted, $actor, 'DOCTOR');
    }

    public function completed(string $appointmentId, User $actor): void
    {
        $appointment = $this->locked($appointmentId);
        $this->states->apply($appointment, AppointmentStatus::Completed, $actor, 'DOCTOR');
        $this->notices->completed($appointment);
    }

    private function locked(string $appointmentId): Appointment
    {
        return Appointment::query()->whereKey($appointmentId)->lockForUpdate()->firstOrFail();
    }
}
