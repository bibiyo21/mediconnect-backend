<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\AppointmentStatus as S;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Appointments\Models\RescheduleProposal;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Consultations\DTOs\AppointmentVisit;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only place an appointment's status changes (architecture.md §8.5). Every change writes appointment_status_history and an audit row.
 * The caller holds the appointment row lock.
 */
final class AppointmentStateMachine
{
    public function __construct(private readonly RecordsAudit $audit, private readonly CoverageChecks $coverage, private readonly AppointmentConsultations $consultations) {}

    /** @return list<S> */
    public static function targets(S $from): array
    {
        return match ($from) {
            S::PendingPayment => [S::Confirmed, S::PendingConfirmation, S::Expired, S::Cancelled],
            S::PendingConfirmation => [S::Confirmed, S::Expired, S::Cancelled],
            S::Confirmed => [S::CheckedIn, S::InProgress, S::Cancelled, S::NoShow],
            S::CheckedIn => [S::InProgress, S::Completed, S::NoShow, S::Cancelled],
            S::InProgress => [S::Completed, S::Interrupted],
            S::Interrupted => [S::InProgress, S::Completed, S::Cancelled],
            S::Completed, S::Cancelled, S::Expired, S::NoShow => [],
        };
    }

    public static function allows(S $from, S $to): bool
    {
        return in_array($to, self::targets($from), true);
    }

    /** A patient's own cancel: only before the start and before check-in (§8.4). After that the clinic or doctor decides (no-show). */
    public static function patientMayCancel(Appointment $appointment): bool
    {
        return in_array(S::from($appointment->status), [S::PendingPayment, S::PendingConfirmation, S::Confirmed], true)
            && CarbonImmutable::now()->lt($appointment->starts_at);
    }

    /** The first history row of a new appointment. */
    public function opened(Appointment $appointment, ?User $actor, string $actorType): void
    {
        $this->history($appointment->id, null, $appointment->status, $actor, $actorType, null, CarbonImmutable::now());
        $this->audit->record('appointments.booked', 'appointment', $appointment->id, ['status' => $appointment->status]);
        if ($appointment->status === S::Confirmed->value) {
            $this->consultations->confirmed($this->visit($appointment));
        }
    }

    /**
     * @param  array<string, mixed>  $columns  other columns that change with the status
     */
    public function apply(Appointment $appointment, S $to, ?User $actor, string $actorType, ?string $reason = null, array $columns = []): void
    {
        $from = S::from($appointment->status);
        if (! self::allows($from, $to)) {
            throw new InvalidAppointmentTransition("An appointment that is {$from->value} cannot become {$to->value}.");
        }
        $now = CarbonImmutable::now();
        // A proposed new time only stands while the appointment stays CONFIRMED where it is.
        $this->supersedeProposal($appointment->id, $actor);
        if (in_array($to, [S::Cancelled, S::Expired, S::NoShow, S::Completed], true)) {
            // Nothing is left to move: close any open rescheduling task of this appointment.
            $columns['needs_rescheduling'] = false;
            DB::table('rescheduling_tasks')->where('appointment_id', $appointment->id)->where('status', '<>', 'RESOLVED')
                ->update(['status' => 'RESOLVED', 'resolution' => 'APPOINTMENT_'.$to->value, 'resolved_at' => $now, 'updated_at' => $now]);
            if ($appointment->payer_type === 'HMO') {
                $this->coverage->close($appointment->id);
            }
        }
        $appointment->forceFill([...$columns, 'status' => $to->value, 'version' => $appointment->version + 1, 'updated_at' => $now])->save();
        $this->history($appointment->id, $from->value, $to->value, $actor, $actorType, $reason, $now);
        $changes = ['from' => $from->value, 'to' => $to->value, 'reason' => $reason];
        if (array_key_exists('refund_eligibility', $columns)) {
            $changes['refund_eligibility'] = $columns['refund_eligibility'];
        }
        $this->audit->record('appointments.status_changed', 'appointment', $appointment->id, $changes, system: $actorType === 'SYSTEM');
        // 8-2: an online visit's consultation follows its booking.
        if ($to === S::Confirmed) {
            $this->consultations->confirmed($this->visit($appointment));
        } elseif (in_array($to, [S::Cancelled, S::Expired, S::NoShow], true)) {
            $this->consultations->closed($appointment->id);
        }
    }

    /** A reschedule keeps the status: the new time, the closed rescheduling task, and a history row with both starts (§8.5). */
    public function moved(Appointment $appointment, BookableSlot $slot, User $actor): void
    {
        $now = CarbonImmutable::now();
        $from = $appointment->starts_at;
        $this->supersedeProposal($appointment->id, $actor);
        DB::table('rescheduling_tasks')->where('appointment_id', $appointment->id)->where('status', '<>', 'RESOLVED')
            ->update(['status' => 'RESOLVED', 'resolution' => 'APPOINTMENT_RESCHEDULED', 'resolved_at' => $now, 'updated_at' => $now]);
        $appointment->forceFill([
            'doctor_availability_slot_id' => $slot->id, 'doctor_service_mode_id' => $slot->serviceModeId,
            'starts_at' => $slot->startsAt, 'ends_at' => $slot->endsAt, 'timezone' => $slot->timezone,
            'needs_rescheduling' => false, 'rescheduled_from_starts_at' => $from,
            'reschedule_count' => (int) $appointment->getAttribute('reschedule_count') + 1,
            'version' => $appointment->version + 1, 'updated_at' => $now,
        ])->save();
        $this->history($appointment->id, $appointment->status, $appointment->status, $actor, 'PATIENT', 'RESCHEDULED', $now, $from, $slot->startsAt);
        $this->audit->record('appointments.rescheduled', 'appointment', $appointment->id,
            ['from_starts_at' => $from->utc()->toIso8601ZuluString(), 'to_starts_at' => $slot->startsAt->utc()->toIso8601ZuluString()]);
        $this->consultations->moved($this->visit($appointment));
    }

    /**
     * Ends an open reschedule proposal and gives up the time it held (D-22b). The caller holds the appointment row lock; the appointment
     * itself, its flag and its refund rules are not touched.
     */
    public function closeProposal(RescheduleProposal $proposal, string $status, ?User $actor): void
    {
        $now = CarbonImmutable::now();
        $proposal->forceFill(['status' => $status, 'resolved_by_user_id' => $actor?->id, 'resolved_at' => $now, 'updated_at' => $now])->save();
        if ($status !== 'ACCEPTED') {
            $hold = AppointmentSlotReservation::query()->whereKey($proposal->reservation_id)->lockForUpdate()->firstOrFail();
            if ($hold->status === 'ACTIVE') {
                $hold->forceFill(['status' => 'RELEASED', 'updated_at' => $now])->save();
            }
            if ($hold->doctor_availability_slot_id !== null) {
                // Resolved here: BookableSlots needs UnpaidAppointments, which needs this class.
                app(BookableSlots::class)->release([$hold->doctor_availability_slot_id]);
            }
        }
        $this->audit->record('appointments.reschedule_proposal_'.strtolower($status), 'appointment', $proposal->appointment_id,
            ['proposal_id' => $proposal->id], system: $actor === null);
    }

    private function supersedeProposal(string $appointmentId, ?User $actor): void
    {
        $proposal = RescheduleProposal::query()->where('appointment_id', $appointmentId)->where('status', 'PENDING')->lockForUpdate()->first();
        if ($proposal !== null) {
            $this->closeProposal($proposal, 'SUPERSEDED', $actor);
        }
    }

    /**
     * D-10 only: an unpaid booking that expired is confirmed because its payment succeeded and the time is still free; where the clinic
     * approves by hand it waits for the clinic until `$confirmBy` instead. Not part of targets(): nothing else may bring an expired
     * appointment back.
     */
    public function reviveAfterLatePayment(Appointment $appointment, string $slotId, ?CarbonImmutable $confirmBy = null): void
    {
        if ($appointment->status !== S::Expired->value) {
            throw new InvalidAppointmentTransition('Only an expired booking can be restored after payment.');
        }
        $now = CarbonImmutable::now();
        $to = $confirmBy === null ? S::Confirmed : S::PendingConfirmation;
        $appointment->forceFill(['status' => $to->value, 'confirm_by' => $confirmBy, 'doctor_availability_slot_id' => $slotId, 'version' => $appointment->version + 1, 'updated_at' => $now])->save();
        $this->history($appointment->id, S::Expired->value, $to->value, null, 'SYSTEM', 'LATE_PAYMENT', $now);
        if ($to === S::Confirmed) {
            $this->consultations->confirmed($this->visit($appointment));
        }
        $this->audit->record('appointments.status_changed', 'appointment', $appointment->id,
            ['from' => S::Expired->value, 'to' => $to->value, 'reason' => 'LATE_PAYMENT'], system: true);
    }

    private function visit(Appointment $appointment): AppointmentVisit
    {
        return new AppointmentVisit($appointment->id, $appointment->doctor_profile_id, $appointment->patient_profile_id,
            (string) $appointment->getAttribute('consultation_type'), $appointment->starts_at, $appointment->ends_at);
    }

    private function history(string $appointmentId, ?string $from, string $to, ?User $actor, string $actorType, ?string $reason, CarbonImmutable $at,
        ?CarbonImmutable $oldStartsAt = null, ?CarbonImmutable $newStartsAt = null): void
    {
        DB::table('appointment_status_history')->insert([
            'appointment_id' => $appointmentId, 'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor?->id,
            'actor_type' => $actorType, 'reason' => $reason, 'occurred_at' => $at, 'old_starts_at' => $oldStartsAt, 'new_starts_at' => $newStartsAt,
        ]);
    }
}
