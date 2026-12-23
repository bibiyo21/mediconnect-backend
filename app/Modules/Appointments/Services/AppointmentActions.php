<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Users\Models\User;
use App\Shared\Database\DatabaseClock;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes to a booked appointment: cancel, check-in, no-show, complete. Authority is judged on the locked row. Lock order: hold, appointment, slot
 * (the same as hold expiry), so a cancel racing an expiry waits instead of deadlocking.
 */
final class AppointmentActions
{
    public function __construct(
        private readonly AppointmentAccess $access,
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentNotices $notices,
        private readonly BookableSlots $slots,
        private readonly CancellationRefunds $refunds,
        private readonly DatabaseClock $clock,
        private readonly AppointmentConsultations $consultations,
    ) {}

    /** @param  string|false|null  $expectedEligibility  the outcome the caller was shown (null: nothing to refund); false: no guard */
    public function cancel(string $appointmentId, User $actor, CancellationReason $reason, string|false|null $expectedEligibility = false): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor, $reason, $expectedEligibility) {
            $party = $this->access->party($actor, $appointment, 'appointments.cancel') ?? $this->refuse($actor, $appointment);
            if (! in_array($reason, CancellationReason::forParty($party), true)) {
                throw ValidationException::withMessages(['reason' => ['This reason is not available to you.']]);
            }
            // A status that can never be cancelled keeps the state machine's own refusal.
            $cancellable = AppointmentStateMachine::allows(AppointmentStatus::from($appointment->status), AppointmentStatus::Cancelled);
            if ($party === CancellationParty::Patient && $cancellable && ! AppointmentStateMachine::patientMayCancel($appointment)) {
                throw new InvalidAppointmentTransition('This appointment has started or you are checked in. Please speak to the clinic.', 'patient_cancel_closed');
            }

            $eligibility = $this->refundEligibility($appointment, $party, $reason);
            // Judged on the locked row, so what the caller agreed to is what gets recorded.
            if ($cancellable && $expectedEligibility !== false && $expectedEligibility !== $eligibility?->value) {
                throw new InvalidAppointmentTransition('The refund outcome has changed. Nothing was cancelled; please review it and confirm again.', 'refund_changed');
            }
            $this->states->apply($appointment, AppointmentStatus::Cancelled, $actor, $this->actorType($party), $reason->value, [
                'cancelled_by_party' => $party->value,
                'cancellation_reason' => $reason->value,
                'refund_eligibility' => $eligibility?->value,
            ]);
            // Same transaction: a recorded entitlement and its request for staff to decide exist together or not at all.
            if ($eligibility !== null) {
                $this->refunds->request($appointment->id, $eligibility, $party === CancellationParty::Patient || $reason === CancellationReason::PatientRequest, $actor->id,
                    $appointment->policy_snapshot['doctor_cancel_refund_percent'] ?? null);
            }
            $this->refunds->closeOpenPayments($appointment->id);
            $this->releaseTime($appointment);
            $this->notices->cancelled($appointment);

            return $appointment;
        });
    }

    /**
     * What a cancel by the patient or guardian would record and ask for if made now. Reads only: the same eligibility rule and the same
     * payment choice as cancel(), nothing written or locked. Who may see it is the caller's job.
     *
     * `free_cancel_until` is when that answer changes: the free-cancel cutoff (in the past once the answer is NONE), or the start while the
     * appointment is flagged `needs_rescheduling` (D-22a; clearing the flag restores the cutoff). Null when there is nothing to refund.
     *
     * @return array{refund_eligibility: string|null, refund_request_amount: array{amount: int, currency: string}|null, free_cancel_until: string|null}
     */
    public function cancellationPreview(Appointment $appointment): array
    {
        $eligibility = $this->refundEligibility($appointment, CancellationParty::Patient, CancellationReason::Other);
        if ($eligibility === null) {
            return ['refund_eligibility' => null, 'refund_request_amount' => null, 'free_cancel_until' => null];
        }

        return [
            'refund_eligibility' => $eligibility->value,
            'refund_request_amount' => $this->refunds->wouldRequest($appointment->id, $eligibility, true, $appointment->policy_snapshot['doctor_cancel_refund_percent'] ?? null),
            'free_cancel_until' => ($this->freeAsFlagged($appointment) ? $appointment->starts_at : $appointment->freeCancelUntil())->utc()->toIso8601ZuluString(),
        ];
    }

    public function checkIn(string $appointmentId, User $actor): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor) {
            $party = $this->frontDesk($actor, $appointment);
            $today = CarbonImmutable::now($appointment->timezone)->toDateString();
            if ($appointment->starts_at->setTimezone($appointment->timezone)->toDateString() !== $today) {
                throw new InvalidAppointmentTransition('Check-in opens on the day of the appointment.', 'not_appointment_day');
            }
            $this->states->apply($appointment, AppointmentStatus::CheckedIn, $actor, $this->actorType($party), null, ['checked_in_at' => CarbonImmutable::now()]);

            return $appointment;
        });
    }

    /**
     * The visit happened: CHECKED_IN or IN_PROGRESS to COMPLETED, once. This starts the doctor's payout hold (it is counted from the history
     * row this writes). A repeat after the first is refused with the status it has now, so a double tap never writes a second row; a replay
     * with the same Idempotency-Key never reaches here. Not before the booked start (database clock, read after the lock): a visit cannot have
     * happened yet, and a completed appointment has no refund path (review-complete-grant B-M1).
     *
     * @param  string|null  $expectedStatus  the status the caller saw; judged on the locked row
     */
    public function complete(string $appointmentId, User $actor, ?string $expectedStatus = null): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor, $expectedStatus) {
            $party = $this->frontDesk($actor, $appointment, 'appointments.complete');
            if ($expectedStatus !== null && $expectedStatus !== $appointment->status) {
                throw new InvalidAppointmentTransition('The appointment has changed since you opened it. Reload it and check its status before you act.', 'appointment_status_changed', ['current_status' => [$appointment->status]]);
            }
            if (! in_array(AppointmentStatus::from($appointment->status), [AppointmentStatus::CheckedIn, AppointmentStatus::InProgress], true)) {
                throw new InvalidAppointmentTransition("An appointment that is {$appointment->status} cannot be completed. Only a checked-in or running one can.", 'not_completable', ['current_status' => [$appointment->status]]);
            }
            // 8-2: an online visit with a consultation is completed by ending it, so the doctor's payout wait cannot start without one.
            if ($this->consultations->awaitsEnd($appointment->id)) {
                throw new InvalidAppointmentTransition('An online visit is completed by ending its consultation.', 'end_consultation', ['current_status' => [$appointment->status]]);
            }
            if ($this->clock->now()->lt($appointment->starts_at)) {
                throw new InvalidAppointmentTransition('An appointment cannot be completed before its start time.', 'too_early');
            }
            $this->states->apply($appointment, AppointmentStatus::Completed, $actor, $this->actorType($party));
            $this->notices->completed($appointment);

            return $appointment;
        });
    }

    public function noShow(string $appointmentId, User $actor): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor) {
            $party = $this->frontDesk($actor, $appointment);
            // Review 6P-8 M-3: a no-show keeps the doctor's fee, and for an online visit nothing proves yet who joined (8-3).
            if ($appointment->getAttribute('consultation_type') === 'ONLINE') {
                throw new InvalidAppointmentTransition('A no-show cannot be recorded for an online visit yet.', 'join_not_proven');
            }
            $grace = (int) ($appointment->policy_snapshot['late_grace_minutes'] ?? config('appointments.policy_defaults.late_grace_minutes'));
            if (CarbonImmutable::now()->lt($appointment->starts_at->addMinutes($grace))) {
                throw new InvalidAppointmentTransition("A no-show can be recorded {$grace} minutes after the start time.", 'within_grace');
            }
            $percent = (int) ($appointment->policy_snapshot['noshow_refund_percent'] ?? config('appointments.policy_defaults.noshow_refund_percent'));
            $this->states->apply($appointment, AppointmentStatus::NoShow, $actor, $this->actorType($party), null, [
                'refund_eligibility' => $appointment->fee_amount > 0 && $appointment->payer_type !== 'HMO' ? RefundEligibility::fromPercent($percent)->value : null,
            ]);
            $this->releaseTime($appointment);

            return $appointment;
        });
    }

    /**
     * D-22 against the rules snapshotted at booking. Free and unpaid appointments have nothing to refund (null). A provider cancellation uses the
     * doctor-cancel percentage; a patient's (also when staff record it for them) is free up to the notice period and nothing after, except
     * that before the start of an appointment flagged `needs_rescheduling` it is free (D-22a). A cutoff kept by a late acceptance stays
     * passed (D-22b).
     */
    private function refundEligibility(Appointment $appointment, CancellationParty $party, CancellationReason $reason): ?RefundEligibility
    {
        // Nothing was captured before confirmation; payment (6.2) judges a late capture from policy_snapshot.
        $unpaid = in_array(AppointmentStatus::from($appointment->status), [AppointmentStatus::PendingPayment, AppointmentStatus::PendingConfirmation], true);
        // An HMO appointment took no money from the patient.
        if ($appointment->fee_amount === 0 || $unpaid || $appointment->payer_type === 'HMO') {
            return null;
        }
        $rule = fn (string $field) => (int) ($appointment->policy_snapshot[$field] ?? config("appointments.policy_defaults.{$field}"));

        if ($party !== CancellationParty::Patient && $reason !== CancellationReason::PatientRequest) {
            return RefundEligibility::fromPercent($rule('doctor_cancel_refund_percent'));
        }

        $free = CarbonImmutable::now()->lte($appointment->freeCancelUntil()) || $this->freeAsFlagged($appointment);

        return $free ? RefundEligibility::Full : RefundEligibility::None;
    }

    /** D-22a: a flagged appointment is free to cancel until it starts. */
    private function freeAsFlagged(Appointment $appointment): bool
    {
        return $appointment->getAttribute('needs_rescheduling') && CarbonImmutable::now()->lt($appointment->starts_at);
    }

    private function releaseTime(Appointment $appointment): void
    {
        AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')->update(['status' => 'RELEASED', 'updated_at' => now()]);
        $slotId = $appointment->getAttribute('doctor_availability_slot_id');
        if (is_string($slotId)) {
            $this->slots->release([$slotId]);
        }
    }

    private function frontDesk(User $actor, Appointment $appointment, string $permission = 'appointments.cancel'): CancellationParty
    {
        // appointments.cancel is the appointment-handling permission the doctor and clinic roles hold (no check-in permission exists).
        $party = $this->access->providerParty($actor, $appointment, $permission);
        if ($party === null || ($party === CancellationParty::Doctor && ! $this->access->doctorStillAssigned($appointment))) {
            $this->refuse($actor, $appointment);
        }

        return $party;
    }

    /** 404 without any standing; 403 for someone who may read the appointment but not do this. */
    private function refuse(User $actor, Appointment $appointment): never
    {
        $sees = $this->access->party($actor, $appointment, 'appointments.view') !== null;
        abort($sees ? 403 : 404, $sees ? 'You are not allowed to do this.' : 'Appointment not found.');
    }

    private function actorType(CancellationParty $party): string
    {
        return match ($party) {
            CancellationParty::Patient => 'PATIENT',
            CancellationParty::Doctor => 'DOCTOR',
            CancellationParty::Clinic => 'STAFF',
            CancellationParty::System => 'SYSTEM',
        };
    }

    /** @param Closure(Appointment): Appointment $work */
    private function locked(string $appointmentId, Closure $work): Appointment
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($appointmentId, $work) {
                DB::table('appointment_slot_reservations')->where('appointment_id', $appointmentId)->where('status', 'ACTIVE')->orderBy('id')->lockForUpdate()->get(['id']);
                $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();
                abort_if($appointment === null, 404, 'Appointment not found.');

                return $work($appointment);
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new AppointmentBusy;
            }
            throw $e;
        }
    }
}
