<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\FeeWaiverReason;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\ClinicLocation;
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
use Throwable;

/**
 * Changes to a booked appointment: cancel, approve, decline, the end of an unanswered approval, check-in, no-show, complete. Authority is judged on the locked row. Lock order: hold, appointment, slot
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
        private readonly RecordsAudit $audit,
        private readonly ClinicAccess $clinics,
    ) {}

    /** @param  string|false|null  $expectedEligibility  the outcome the caller was shown (null: nothing to refund); false: no guard */
    public function cancel(string $appointmentId, User $actor, CancellationReason $reason, string|false|null $expectedEligibility = false, ?bool $expectedByItself = null): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor, $reason, $expectedEligibility, $expectedByItself) {
            $party = $this->access->party($actor, $appointment, 'appointments.cancel') ?? $this->refuse($actor, $appointment);
            // Whoever made the booking and no longer acts for the patient is left with the clinic's or doctor's capacity only, which
            // they may not use on it (review book12 B-2).
            abort_if($party !== CancellationParty::Patient && $this->access->isOwnVisit($actor, $appointment), 403, 'You cannot cancel a visit you booked as the clinic or doctor.');
            if (! in_array($reason, CancellationReason::forParty($party), true)) {
                // The clinic or doctor whose own visit this is, or that of someone they act for, cancels as the patient only: a clinic
                // cancel returns the whole fee (extends review book11 F-3).
                $provider = $party === CancellationParty::Patient ? $this->access->providerParty($actor, $appointment, 'appointments.cancel') : null;
                abort_if($provider !== null && in_array($reason, CancellationReason::forParty($provider), true), 403, 'You cannot cancel your own visit, or that of someone you act for, as the clinic or doctor.');
                throw ValidationException::withMessages(['reason' => ['This reason is not available to you.']]);
            }
            // A status that can never be cancelled keeps the state machine's own refusal.
            $cancellable = AppointmentStateMachine::allows(AppointmentStatus::from($appointment->status), AppointmentStatus::Cancelled);
            if ($party === CancellationParty::Patient && $cancellable && ! AppointmentStateMachine::patientMayCancel($appointment)) {
                throw new InvalidAppointmentTransition('This appointment has started or you are checked in. Please speak to the clinic.', 'patient_cancel_closed');
            }

            // Withdrawn before the clinic approved it: all of the money goes back by itself (Q4 = A), whoever cancels and whenever.
            $waiting = $appointment->status === AppointmentStatus::PendingConfirmation->value;
            [$eligibility, $kept] = $this->refundOutcome($appointment, $party, $reason);
            // Judged on the locked row, so what the caller agreed to is what gets recorded.
            if ($cancellable && (($expectedEligibility !== false && $expectedEligibility !== $eligibility?->value)
                || ($expectedByItself !== null && $expectedByItself !== ($waiting && $eligibility !== null)))) {
                throw new InvalidAppointmentTransition('The refund outcome has changed. Nothing was cancelled; please review it and confirm again.', 'refund_changed');
            }
            $this->states->apply($appointment, AppointmentStatus::Cancelled, $actor, $this->actorType($party), $reason->value, [
                'cancelled_by_party' => $party->value,
                'cancellation_reason' => $reason->value,
                'refund_eligibility' => $eligibility?->value,
            ]);
            // Same transaction: a recorded entitlement and its request for staff to decide exist together or not at all.
            if ($waiting) {
                $this->refunds->returnUnapproved($appointment->id);
            } elseif ($eligibility !== null) {
                $this->refunds->request($appointment->id, $eligibility, $party === CancellationParty::Patient || $reason === CancellationReason::PatientRequest, $actor->id,
                    $appointment->policy_snapshot['doctor_cancel_refund_percent'] ?? null, kept: $kept);
            }
            $this->refunds->closeOpenPayments($appointment->id);
            $this->releaseTime($appointment);
            $this->notices->cancelled($appointment);

            return $appointment;
        });
    }

    /**
     * What a cancel by the patient or guardian would record and ask for if made now. Reads only: the same outcome rule and the same
     * payment choice as cancel(), nothing written or locked. Who may see it is the caller's job.
     *
     * `free_cancel_until` is when that answer changes: the free-cancel cutoff (in the past once it has passed), or the start while the
     * appointment is flagged `needs_rescheduling` (D-22a; clearing the flag restores the cutoff) or nothing is ever kept. Null when there
     * is nothing to refund, or the accepted terms never return the reservation fee.
     *
     * @return array{refund_eligibility: string|null, refund_request_amount: array{amount: int, currency: string}|null, free_cancel_until: string|null, refund_by_itself?: true}
     */
    public function cancellationPreview(Appointment $appointment): array
    {
        [$eligibility, $kept] = $this->refundOutcome($appointment, CancellationParty::Patient, CancellationReason::Other);
        if ($eligibility === null) {
            return ['refund_eligibility' => null, 'refund_request_amount' => null, 'free_cancel_until' => null];
        }

        // While it waits for the clinic, the money goes back whenever it is withdrawn, at the latest when the clinic's time ends.
        $waitingUntil = self::waitingUntil($appointment);
        $terms = $appointment->refundTerms();
        $late = $terms === null ? null : BookingTermsCalculator::keptOnLateCancel($terms['reservation_fee'], $terms['rule']);
        $until = $waitingUntil ?? match (true) {
            $this->freeAsFlagged($appointment), $late === 0 => $appointment->starts_at,
            ($terms['rule'] ?? null) === 'NON_REFUNDABLE' => null,
            default => $appointment->freeCancelUntil(),
        };

        return [
            'refund_eligibility' => $eligibility->value,
            'refund_request_amount' => $this->refunds->wouldRequest($appointment->id, $eligibility, true, $appointment->policy_snapshot['doctor_cancel_refund_percent'] ?? null, $kept),
            'free_cancel_until' => $until?->utc()->toIso8601ZuluString(),
            // Only while it waits for the clinic: the money then goes back without anyone deciding it (web18b).
            ...($waitingUntil === null ? [] : ['refund_by_itself' => true]),
        ];
    }

    /**
     * The clinic or doctor accepts a booking that waits for approval (booking fees increment 6). Judged on the locked row, so of two
     * answers the second is refused.
     */
    public function approve(string $appointmentId, User $actor): Appointment
    {
        return $this->answer($appointmentId, $actor, function (Appointment $appointment, CancellationParty $party) use ($actor): void {
            $this->states->apply($appointment, AppointmentStatus::Confirmed, $actor, $this->actorType($party));
            $this->recordAnswer('appointments.approved', $appointment);
            $this->notices->approved($appointment);
        });
    }

    /** The clinic or doctor turns it down: cancelled as BOOKING_DECLINED, the time released and anything paid online returned in full. */
    public function decline(string $appointmentId, User $actor): Appointment
    {
        return $this->answer($appointmentId, $actor, function (Appointment $appointment, CancellationParty $party) use ($actor): void {
            $this->states->apply($appointment, AppointmentStatus::Cancelled, $actor, $this->actorType($party), CancellationReason::BookingDeclined->value, [
                'cancelled_by_party' => $party->value,
                'cancellation_reason' => CancellationReason::BookingDeclined->value,
                'refund_eligibility' => $this->paidOnline($appointment) ? RefundEligibility::Full->value : null,
            ]);
            $this->refunds->returnUnapproved($appointment->id);
            $this->refunds->closeOpenPayments($appointment->id);
            $this->releaseTime($appointment);
            $this->recordAnswer('appointments.declined', $appointment);
            $this->notices->declined($appointment);
        });
    }

    /**
     * A clinic manager waives the reservation fee of a booking that waits for it (booking fees increment 12, booking-fees-design.md
     * section 5). The booking is confirmed with nothing paid online and everything due at the clinic; its open payment is closed, and
     * money that still arrives is an extra charge Finance returns in full (D-10d). Judged on the locked row. No withdrawal.
     */
    public function waiveFee(string $appointmentId, User $actor, FeeWaiverReason $reason): Appointment
    {
        abort_unless($this->slots->bookingSettingsEnabled(), 404);

        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor, $reason) {
            if (! $this->mayGrantWaiver($actor, $appointment)) {
                $this->refuse($actor, $appointment);
            }
            $refusal = $this->waiverRefusal($appointment);
            if ($refusal !== null) {
                throw new InvalidAppointmentTransition($refusal[1], $refusal[0], ['current_status' => [$appointment->status]]);
            }
            $waiver = ['source' => 'STAFF', 'reason_code' => $reason->value,
                'amount_waived' => (int) DB::table('appointment_terms')->where('appointment_id', $appointment->id)->value('reservation_fee')];
            DB::table('reservation_fee_waivers')->insert(['appointment_id' => $appointment->id, ...$waiver, 'authorized_by' => $actor->id]);
            $appointment->forgetPaymentChoice();
            // Where the clinic approves by hand, the manager's waiver is that approval: the time is one the patient may no longer move.
            $approval = DB::table('appointment_terms')->where('appointment_id', $appointment->id)->value('approval_mode') === 'MANUAL'
                ? ['confirm_by' => CarbonImmutable::now()->startOfSecond()] : [];
            $this->states->apply($appointment, AppointmentStatus::Confirmed, $actor, $this->actorType(CancellationParty::Clinic), 'FEE_WAIVED', $approval);
            AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')->update(['status' => 'CONVERTED', 'updated_at' => now()]);
            $slotId = $appointment->getAttribute('doctor_availability_slot_id');
            if (is_string($slotId)) {
                $this->slots->markBooked($slotId);
            }
            $this->audit->record('appointments.fee_waived', 'appointment', $appointment->id, $waiver,
                clinicId: ClinicLocation::whereKey($appointment->clinic_location_id)->value('clinic_id'));
            $this->refunds->closeOpenPayments($appointment->id);
            $this->notices->confirmed($appointment, 'The clinic waived the reservation fee. Your appointment is confirmed.');

            return $appointment;
        });
    }

    /** Whether waiveFee() would be accepted from this user now. Reads only. */
    public function mayWaive(User $user, Appointment $appointment): bool
    {
        // Asked only of a booking that waits for payment, so other reads cost nothing more.
        return $appointment->status === AppointmentStatus::PendingPayment->value && $this->slots->bookingSettingsEnabled()
            && $this->mayGrantWaiver($user, $appointment) && $this->waiverRefusal($appointment) === null;
    }

    /**
     * A member of the appointment's location whose clinic role holds the permission, never for their own visit (isOwnVisit). No global
     * role passes.
     */
    private function mayGrantWaiver(User $user, Appointment $appointment): bool
    {
        return $appointment->clinic_location_id !== null
            && $this->clinics->memberAllowsAtLocation($user, 'appointments.waive_fee', $appointment->clinic_location_id)
            && ! $this->access->isOwnVisit($user, $appointment);
    }

    /** @return array{0: string, 1: string}|null reason code and message when this booking's fee cannot be waived now */
    private function waiverRefusal(Appointment $appointment): ?array
    {
        if (DB::table('reservation_fee_waivers')->where('appointment_id', $appointment->id)->exists()) {
            return ['already_waived', 'The reservation fee of this booking was already waived or reduced.'];
        }
        if ($appointment->status !== AppointmentStatus::PendingPayment->value) {
            return ['not_awaiting_payment', 'This appointment is not waiting for a payment.'];
        }
        if (! AppointmentSlotReservation::query()->where('appointment_id', $appointment->id)->where('status', 'ACTIVE')->where('expires_at', '>', CarbonImmutable::now())->exists()) {
            return ['hold_expired', 'The time held for this booking has ended. The patient can book again.'];
        }
        if ($appointment->starts_at->lte(CarbonImmutable::now())) {
            return ['appointment_started', 'This appointment has already started.'];
        }
        // Only a booking whose accepted terms leave the rest to the clinic: one paid in full online keeps the choice its patient made.
        if (! $appointment->paysReservationFeeOnly()) {
            return ['nothing_to_waive', 'This booking has no reservation fee to waive.'];
        }

        return null;
    }

    /**
     * Ends the wait of bookings whose deadline passed: EXPIRED and the time released. Each in its own transaction, judged again under the
     * row lock, so an answer in progress wins or loses as a whole. At most 1000 a run; returns how many expired.
     */
    public function expireUnanswered(): int
    {
        $done = 0;
        $due = Appointment::query()->where('status', AppointmentStatus::PendingConfirmation->value)->where('confirm_by', '<=', $this->clock->now())
            ->orderBy('confirm_by')->limit(1000)->pluck('id');
        foreach ($due as $id) {
            $expired = false;
            try {
                $this->locked((string) $id, function (Appointment $appointment) use (&$expired) {
                    if (self::waitingUntil($appointment)?->lte($this->clock->now()) === true) {
                        $this->states->apply($appointment, AppointmentStatus::Expired, null, 'SYSTEM', 'APPROVAL_EXPIRED', [
                            'refund_eligibility' => $this->paidOnline($appointment) ? RefundEligibility::Full->value : null,
                        ]);
                        $this->refunds->returnUnapproved($appointment->id);
                        $this->refunds->closeOpenPayments($appointment->id);
                        $this->releaseTime($appointment);
                        $this->notices->approvalExpired($appointment);
                        $expired = true;
                    }

                    return $appointment;
                });
                $done += (int) $expired;
            } catch (AppointmentBusy) {
                // The next run takes it; past its deadline it can no longer be answered meanwhile.
            } catch (Throwable $e) {
                // One booking that cannot be ended must not hold back every later one (review book9 B-3).
                report($e);
            }
        }

        return $done;
    }

    /** The deadline of a booking that waits for approval; null for every other one, including an old HMO row that waits with its hold. */
    public static function waitingUntil(Appointment $appointment): ?CarbonImmutable
    {
        return $appointment->status === AppointmentStatus::PendingConfirmation->value ? $appointment->confirm_by : null;
    }

    /**
     * The capacity in which the user may approve or decline: the clinic of the location, or the appointment's doctor while still assigned
     * there. Never the patient, their guardian or whoever made the booking, whatever else they are.
     */
    public function approverParty(User $user, Appointment $appointment): ?CancellationParty
    {
        $party = $this->access->providerParty($user, $appointment, 'appointments.approve');
        if ($party === null || ($party === CancellationParty::Doctor && ! $this->access->doctorStillAssigned($appointment))
            || $this->access->isOwnVisit($user, $appointment)) {
            return null;
        }

        return $party;
    }

    /** @param Closure(Appointment, CancellationParty): void $work */
    private function answer(string $appointmentId, User $actor, Closure $work): Appointment
    {
        return $this->locked($appointmentId, function (Appointment $appointment) use ($actor, $work) {
            $party = $this->approverParty($actor, $appointment) ?? $this->refuse($actor, $appointment);
            $deadline = self::waitingUntil($appointment);
            if ($deadline === null) {
                throw new InvalidAppointmentTransition('This booking is not waiting for approval.', 'not_waiting_approval', ['current_status' => [$appointment->status]]);
            }
            // The job may not have run yet: the deadline, not the job, ends the wait.
            if ($deadline->lte($this->clock->now())) {
                throw new InvalidAppointmentTransition('The time to answer this booking has passed.', 'approval_deadline_passed', ['current_status' => [$appointment->status]]);
            }
            $work($appointment, $party);

            return $appointment;
        });
    }

    private function recordAnswer(string $action, Appointment $appointment): void
    {
        $this->audit->record($action, 'appointment', $appointment->id, ['status' => $appointment->status],
            clinicId: ClinicLocation::whereKey($appointment->clinic_location_id)->value('clinic_id'));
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
            $terms = $appointment->refundTerms();
            $grace = $terms['late_grace_minutes'] ?? (int) ($appointment->policy_snapshot['late_grace_minutes'] ?? config('appointments.policy_defaults.late_grace_minutes'));
            if (CarbonImmutable::now()->lt($appointment->starts_at->addMinutes($grace))) {
                throw new InvalidAppointmentTransition("A no-show can be recorded {$grace} minutes after the start time.", 'within_grace');
            }
            $priced = $appointment->fee_amount > 0 && $appointment->payer_type !== 'HMO' && ! $appointment->paysAtClinic();
            $kept = null;
            if ($terms === null) {
                $percent = (int) ($appointment->policy_snapshot['noshow_refund_percent'] ?? config('appointments.policy_defaults.noshow_refund_percent'));
                $eligibility = RefundEligibility::fromPercent($percent);
            } else {
                // A time the clinic itself had to change (D-22a) is not the patient's to lose.
                $kept = $appointment->getAttribute('needs_rescheduling') ? 0 : BookingTermsCalculator::keptOnNoShow($terms['reservation_fee'], $terms['noshow_refund_percent']);
                $eligibility = self::keeping($kept, $terms['online_due']);
            }
            $this->states->apply($appointment, AppointmentStatus::NoShow, $actor, $this->actorType($party), null, [
                'refund_eligibility' => $priced ? $eligibility->value : null,
            ]);
            // Only under accepted terms: an earlier booking was promised no request.
            if ($priced && $kept !== null) {
                $this->refunds->requestForNoShow($appointment->id, $eligibility, $actor->id, $kept);
            }
            $this->releaseTime($appointment);

            return $appointment;
        });
    }

    /**
     * What a cancel made now returns: D-22 against the rules snapshotted at booking and, from increment 10, the refund terms accepted with
     * it, never the clinic's settings of today. Free and unpaid appointments have nothing to refund (null). What the clinic or doctor
     * cancels returns all of the money of a booking with terms (the owner's rule); an older one, the doctor-cancel percentage. A patient's
     * cancel (also one staff record for them) is free up to the notice period; after it an older booking returns nothing, and one with
     * refund terms keeps the reservation fee and returns the rest (Q3). Before the start of an appointment flagged `needs_rescheduling` it
     * is free (D-22a), and under accepted terms also after it. A cutoff kept by a late acceptance stays passed (D-22b).
     *
     * @return array{RefundEligibility|null, int|null} what is returned, and the centavos kept of the money paid online where the terms say
     */
    private function refundOutcome(Appointment $appointment, CancellationParty $party, CancellationReason $reason): array
    {
        // Waiting for the clinic: nothing was agreed yet, so what was paid online goes back whole (booking fees increment 9).
        if ($appointment->status === AppointmentStatus::PendingConfirmation->value) {
            return [$this->paidOnline($appointment) ? RefundEligibility::Full : null, null];
        }
        // Nothing was captured before a payment; a late capture is judged by payment (6.2).
        $unpaid = $appointment->status === AppointmentStatus::PendingPayment->value;
        // An HMO appointment took no money from the patient, and neither did one to be paid at the clinic.
        if ($appointment->fee_amount === 0 || $unpaid || $appointment->payer_type === 'HMO' || $appointment->paysAtClinic()) {
            return [null, null];
        }

        if ($party !== CancellationParty::Patient && $reason !== CancellationReason::PatientRequest) {
            // What the provider caused returns everything (booking-fees-design.md section 6), not the platform's percentage.
            return [$appointment->hasTerms() ? RefundEligibility::Full : RefundEligibility::fromPercent((int) ($appointment->policy_snapshot['doctor_cancel_refund_percent']
                ?? config('appointments.policy_defaults.doctor_cancel_refund_percent'))), null];
        }

        $terms = $appointment->refundTerms();
        // Under accepted terms the flag counts after the start too: the clinic caused the change, so what the patient gets must not depend
        // on the word staff choose afterwards, as it does not for a missed visit (review book10 R-3).
        $free = $this->freeAsFlagged($appointment) || ($terms !== null && $appointment->getAttribute('needs_rescheduling')) || match ($terms['rule'] ?? null) {
            'FREE' => true,
            'NON_REFUNDABLE' => false,
            default => CarbonImmutable::now()->lte($appointment->freeCancelUntil()),
        };
        if ($terms === null) {
            return [$free ? RefundEligibility::Full : RefundEligibility::None, null];
        }
        $kept = $free ? 0 : BookingTermsCalculator::keptOnLateCancel($terms['reservation_fee'], $terms['rule']);

        return [self::keeping($kept, $terms['online_due']), $kept];
    }

    private static function keeping(int $kept, int $paidOnline): RefundEligibility
    {
        return match (true) {
            $kept <= 0 => RefundEligibility::Full,
            $kept >= $paidOnline => RefundEligibility::None,
            default => RefundEligibility::Partial,
        };
    }

    /** A waiting booking that had something to pay online can only wait with it captured (the database guard). */
    private function paidOnline(Appointment $appointment): bool
    {
        return DB::table('appointment_terms')->where('appointment_id', $appointment->id)->where('online_due', '>', 0)->exists();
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
        if ($party === null || ($party === CancellationParty::Doctor && ! $this->access->doctorStillAssigned($appointment))
            // Nobody records their own visit, one they booked, or that of someone they act for: a colleague or the doctor does it.
            || $this->access->isOwnVisit($actor, $appointment)) {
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
