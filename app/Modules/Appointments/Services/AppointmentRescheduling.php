<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves a CONFIRMED appointment onto the caller's new hold (increment 6.3, architecture.md §8.3 and §8.5). The same row keeps its fee and
 * booking rules; no money moves. One transaction takes the new time and gives up the old one, so a refusal leaves the old time in place.
 * Lock order: hold, appointment, slot. appointments_doctor_no_overlap has the last word.
 *
 * A doctor or clinic never moves a booking: they propose, and the patient's acceptance runs this same move (D-22b, RescheduleProposals).
 *
 * Deliberately narrow, because the rules for the rest are not decided: the patient or guardian only, the same doctor and service, the same
 * price, and a paid booking only while it could still be cancelled for free, or while the clinic's or doctor's own change has it flagged
 * `needs_rescheduling` (D-22a). A move clears the flag, so the new time follows the normal rules.
 */
final class AppointmentRescheduling
{
    public function __construct(
        private readonly AppointmentAccess $access,
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentNotices $notices,
        private readonly BookableSlots $slots,
        private readonly CoverageChecks $coverage,
        private readonly SlotTermsResolver $terms,
    ) {}

    /**
     * Whether this appointment, as it is now, may be moved by its patient. The new time is judged separately.
     *
     * @param  bool  $window  the patient's own move: the paid free-cancel window and a clinic's approval apply; neither does to a time the
     *                        clinic or doctor proposed (D-22b)
     * @return array{0: string, 1: string}|null reason code and message when it may not
     */
    public static function refusal(Appointment $appointment, bool $window = true): ?array
    {
        if ($appointment->status !== AppointmentStatus::Confirmed->value) {
            return ['reschedule_not_confirmed', 'Only a confirmed appointment can be moved.'];
        }
        $now = CarbonImmutable::now();
        if ($appointment->starts_at->lte($now)) {
            return ['reschedule_started', 'This appointment has started. Please speak to the clinic.'];
        }
        // A clinic that approves by hand approved this time too (review book6 A-1): only it may give another. `confirm_by` marks a booking
        // that waited for its answer.
        if ($window && $appointment->confirm_by !== null) {
            // A flagged one has a time that no longer works, so asking to keep it is no answer (review book7 B-2).
            return ['reschedule_needs_approval', $appointment->getAttribute('needs_rescheduling')
                ? 'This time no longer works. The clinic must give you a new time, or you can cancel and book again.'
                : 'The clinic approved this time. To change it, ask the clinic for a new time, or cancel and book again.'];
        }
        // Without this, a paid booking could be moved far ahead and then cancelled for a full refund (D-22). A flagged one already earns
        // that refund (D-22a); only provider and platform changes set the flag.
        if ($window && $appointment->fee_amount > 0 && $appointment->payer_type !== 'HMO' && ! $appointment->getAttribute('needs_rescheduling') && $now->gt($appointment->freeCancelUntil()) && ! $appointment->paysAtClinic()) {
            $message = $appointment->free_cancel_until === null
                ? "A paid appointment can be moved up to {$appointment->freeCancellationHours()} hours before it starts. Please speak to the clinic."
                : 'The time for changing this paid appointment yourself has passed. Please speak to the clinic.';

            return ['reschedule_window_closed', $message];
        }

        return null;
    }

    public function reschedule(string $appointmentId, string $reservationId, User $actor): Appointment
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->move($appointmentId, $reservationId, $actor));
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new AppointmentBusy;
            }
            if (in_array($e->getCode(), ['23505', '23P01'], true)) {
                Log::info('Reschedule rejected', ['metric' => 'DOUBLE_BOOKING_REJECTIONS', 'reason' => (string) $e->getCode()]);
                throw new SlotUnavailable;
            }
            throw $e;
        }
    }

    private function move(string $appointmentId, string $reservationId, User $actor): Appointment
    {
        // Locked first (lock order), judged only after the caller's standing on the appointment.
        // With the appointment's own holds (an open proposal's), which the move releases.
        $hold = AppointmentSlotReservation::query()
            ->where(fn ($q) => $q->where(fn ($own) => $own->whereKey($reservationId)->where('booked_by_user_id', $actor->id))
                ->orWhere(fn ($open) => $open->where('appointment_id', $appointmentId)->where('status', 'ACTIVE')))
            ->orderBy('id')->lockForUpdate()->get()
            ->first(fn (AppointmentSlotReservation $h) => $h->id === strtolower($reservationId) && $h->booked_by_user_id === $actor->id);
        $appointment = Appointment::query()->whereKey($appointmentId)->lockForUpdate()->first();
        abort_if($appointment === null, 404, 'Appointment not found.');
        $this->assertPatient($actor, $appointment);

        $refusal = self::refusal($appointment);
        if ($refusal !== null) {
            throw new InvalidAppointmentTransition($refusal[1], $refusal[0]);
        }

        abort_if($hold === null, 404, 'Hold not found.');
        if ($hold->patient_profile_id !== $appointment->patient_profile_id) {
            throw new InvalidAppointmentTransition('The held time is for another patient.', 'reschedule_other_patient');
        }
        $this->moveOnto($appointment, $hold, $actor, null, 'Your hold on this time has ended or was already used. Please choose a time again.');

        return $appointment;
    }

    /**
     * The move itself, for the patient's own hold and for a proposed one. The caller holds the hold and appointment row locks and has
     * judged who may do this and whether the appointment may move.
     *
     * @param  string|null  $holdFor  the appointment the hold must belong to: none for the patient's own hold
     */
    public function moveOnto(Appointment $appointment, AppointmentSlotReservation $hold, User $actor, ?string $holdFor, string $gone): void
    {
        $expiresAt = CarbonImmutable::parse((string) $hold->getAttribute('expires_at'));
        if ($hold->status !== 'ACTIVE' || $expiresAt->lte(CarbonImmutable::now()) || $hold->appointment_id !== $holdFor || $hold->doctor_availability_slot_id === null) {
            throw new SlotUnavailable($gone);
        }

        $slot = $this->slots->lockForBooking($hold->doctor_availability_slot_id);
        $this->assertSameTerms($appointment, $slot);
        // The patient's own move only: a time the clinic or doctor proposed is their answer to it.
        if ($holdFor === null) {
            $this->assertStillWithoutPayment($appointment, $slot);
        }
        // HMO never blocks a visit (owner, 2026-12-22): a card, acceptance or accreditation that does not hold on the new date still moves, and
        // the clinic answers again. Once the patient agreed to pay, nothing is asked again. The check is locked before the card.
        $covered = null;
        if ($appointment->payer_type === 'HMO' && ! $this->coverage->lockForMove($appointment->id)) {
            $covered = $this->coverage->prepareForMove((string) $appointment->getAttribute('hmo_membership_id'), $appointment->patient_profile_id, $slot->doctorProfileId,
                (string) $slot->clinicLocationId, $slot->consultationType, $slot->startsAt->setTimezone($slot->timezone)->toDateString());
        }

        $oldSlotId = $appointment->getAttribute('doctor_availability_slot_id');
        $this->states->moved($appointment, $slot, $actor);
        $hold->forceFill(['appointment_id' => $appointment->id, 'status' => 'CONVERTED'])->save();
        // Owner decision 2026-12-22: HMO never holds up the visit. It stays CONFIRMED and the clinic is asked about coverage again.
        if ($covered !== null) {
            $this->coverage->reopen($covered, $appointment->id);
        }
        $this->slots->markBooked($slot->id);
        if (is_string($oldSlotId)) {
            $this->slots->release([$oldSlotId]);
        }
        $this->notices->rescheduled($appointment);
    }

    /**
     * The patient's own move goes only where the clinic would take the booking for the new time without approving it by hand (review book7
     * B-1, as book6 A-1; booking fees increment 9 for one paid online). One with nothing paid online also needs that way to pay still
     * offered. Without the platform switch there are no such rules.
     */
    private function assertStillWithoutPayment(Appointment $appointment, BookableSlot $slot): void
    {
        if ($appointment->payer_type === 'HMO') {
            return;
        }
        if ($appointment->fee_amount > 0 && ! $appointment->paysAtClinic()) {
            // Paid online under terms: it may not move onto a time the clinic would now have to approve (booking fees increment 9). One
            // booked without terms moves as before.
            if (DB::table('appointment_terms')->where('appointment_id', $appointment->id)->exists()
                && $this->termsAt($appointment, $slot)?->approvalMode === 'MANUAL') {
                throw $this->termsChanged();
            }

            return;
        }
        // A staff waiver never leaves the patient less than the paid fee would (increment 12): while a paid booking could still be moved, this
        // one can too, and afterwards it is held to the rules of paying at the clinic, the fee aside.
        $waived = DB::table('reservation_fee_waivers')->where('appointment_id', $appointment->id)->where('source', 'STAFF')->exists();
        $terms = $this->termsAt($appointment, $slot, $waived);
        if ($terms === null) {
            return;
        }
        // While a paid one could still be moved (before the free cancellation time, or flagged by the clinic's own change, D-22a), only
        // the clinic's approval holds a waived one back.
        if ($waived && (CarbonImmutable::now()->lte($appointment->freeCancelUntil()) || $appointment->getAttribute('needs_rescheduling'))) {
            if ($terms->approvalMode === 'MANUAL') {
                throw $this->termsChanged();
            }

            return;
        }
        $approval = $appointment->fee_amount === 0 ? $terms->approvalMode : $terms->option(PaymentChoice::Clinic)?->approvalMode;
        if ($approval !== 'AUTO') {
            throw $this->termsChanged();
        }
    }

    /** The terms the new time would be booked under. */
    private function termsAt(Appointment $appointment, BookableSlot $slot, bool $feeWaived = false): ?SlotTerms
    {
        try {
            return $this->terms->for($slot, $appointment->patient_profile_id, false, CarbonImmutable::now(), $feeWaived);
        } catch (SlotUnavailable) {
            // Too soon for an approving clinic to answer. No move goes to such a clinic's times, so later ones are no use (review book9 N-4).
            throw $this->termsChanged();
        }
    }

    private function termsChanged(): InvalidAppointmentTransition
    {
        return new InvalidAppointmentTransition('The clinic\'s booking rules for this time are different. Ask the clinic for a new time, or cancel and book again.', 'reschedule_terms_changed');
    }

    /** 404 without any standing, 403 for someone who may only read it; a doctor or clinic who may reschedule is told to propose instead. */
    public function assertPatient(User $actor, Appointment $appointment): void
    {
        $party = $this->access->party($actor, $appointment, 'appointments.reschedule');
        if ($party === null) {
            $sees = $this->access->party($actor, $appointment, 'appointments.view') !== null;
            abort($sees ? 403 : 404, $sees ? 'You are not allowed to do this.' : 'Appointment not found.');
        }
        if ($party !== CancellationParty::Patient) {
            throw new InvalidAppointmentTransition('Only the patient or their guardian can do this. A clinic or doctor proposes a new time instead.', 'reschedule_patient_only');
        }
    }

    public function assertSameTerms(Appointment $appointment, BookableSlot $slot): void
    {
        // The mode, not the service row: editing a service replaces its row and repoints the mode (DoctorServices::change).
        if ($slot->doctorProfileId !== $appointment->doctor_profile_id || $slot->serviceModeId !== $appointment->getAttribute('doctor_service_mode_id')) {
            throw new InvalidAppointmentTransition('Choose a time for the same doctor and service. For another one, cancel and book again.', 'reschedule_other_service');
        }
        if ($slot->feeAmount !== $appointment->fee_amount || $slot->currency !== $appointment->currency) {
            throw new InvalidAppointmentTransition('The fee for this service has changed, so the appointment cannot be moved.', 'reschedule_price_differs');
        }
    }
}
