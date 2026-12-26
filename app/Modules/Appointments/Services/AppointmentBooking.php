<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\PaymentOption;
use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use App\Shared\Database\BookingLocks;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns the caller's ACTIVE hold into an in-person appointment, self-pay or HMO (architecture.md §8.3). Lock order: account and patient
 * (only where a limit is counted: HMO and pay at clinic), hold, then slot. PostgreSQL decides: appointments_doctor_no_overlap refuses a double booking even if every check above it
 * is wrong.
 *
 * A priced self-pay booking is PENDING_PAYMENT and keeps its hold ACTIVE until it is paid (Payments) or the hold expires; a free one is
 * CONFIRMED at once, or PENDING_CONFIRMATION when the accepted terms say the clinic approves by hand (booking fees increment 6). One the
 * patient chose to pay at the clinic (increment 7) goes the same way as a free one, with nothing paid and a limit on how many. One that
 * pays only the reservation fee (increment 8) is PENDING_PAYMENT like one paid in full; the amount asked is the stored online due. An HMO
 * booking is CONFIRMED at once, with a PENDING coverage check the clinic answers before or at the visit (owner decision 2026-12-22). No
 * payment can be started for it.
 */
final class AppointmentBooking
{
    /** Unambiguous characters only (no 0/O, 1/I/L): people read the code out at the clinic. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly BookableSlots $slots,
        private readonly AppointmentAccess $access,
        private readonly AppointmentStateMachine $states,
        private readonly AppointmentNotices $notices,
        private readonly CoverageChecks $coverage,
        private readonly SlotTermsResolver $terms,
        private readonly RecordsAudit $audit,
    ) {}

    /**
     * @param  string|null  $membershipId  set for an HMO booking
     * @param  string|null  $acceptedTerms  the hash of the terms the patient was shown; null books as a client that shows none
     * @param  PaymentChoice  $choice  how a priced self-pay visit is paid; anything but in full online needs accepted terms that offer it
     */
    public function book(string $reservationId, User $actor, ?string $membershipId = null, ?string $acceptedTerms = null, PaymentChoice $choice = PaymentChoice::FullOnline): Appointment
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->create($reservationId, $actor, $membershipId, $acceptedTerms, $choice));
        } catch (QueryException $e) {
            // 55P03 / 40P01: a lock wait or deadlock. The hold may still be good, so the same request can be retried.
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new AppointmentBusy;
            }
            // 23P01: overlapping live appointment of the doctor; 23505: a unique rule.
            if (in_array($e->getCode(), ['23505', '23P01'], true)) {
                Log::info('Booking rejected', ['metric' => 'DOUBLE_BOOKING_REJECTIONS', 'reason' => (string) $e->getCode()]);
                throw new SlotUnavailable;
            }
            throw $e;
        }
    }

    private function create(string $reservationId, User $actor, ?string $membershipId, ?string $acceptedTerms, PaymentChoice $choice): Appointment
    {
        // HMO and pay-at-clinic visits hold a doctor's time unpaid, so their count is capped. Locks first, as SlotHolds does, so parallel bookings are counted one by one.
        $patient = $membershipId === null && $choice !== PaymentChoice::Clinic ? null : AppointmentSlotReservation::query()->whereKey($reservationId)->where('booked_by_user_id', $actor->id)->value('patient_profile_id');
        if ($patient !== null) {
            BookingLocks::take($actor->id, (string) $patient);
        }
        $hold = AppointmentSlotReservation::query()->whereKey($reservationId)->where('booked_by_user_id', $actor->id)->lockForUpdate()->first();
        // A guardian whose link was revoked after taking the hold can no longer use it.
        abort_if($hold === null || ! $this->access->mayActForPatient($actor, $hold->patient_profile_id), 404, 'Hold not found.');

        $now = CarbonImmutable::now();
        $expiresAt = CarbonImmutable::parse((string) $hold->getAttribute('expires_at'));
        if ($hold->status !== 'ACTIVE' || $expiresAt->lte($now) || $hold->doctor_availability_slot_id === null) {
            throw new SlotUnavailable('Your hold on this time has ended. Please choose a time again.');
        }
        if ($hold->appointment_id !== null) {
            throw new SlotUnavailable('This hold was already used for a booking.');
        }

        // One time for the whole booking: a version of the settings that starts while it runs does not count.
        $slot = $this->slots->lockForBooking($hold->doctor_availability_slot_id, $now);
        if ($slot->consultationType !== 'IN_PERSON') {
            throw ValidationException::withMessages(['reservation_id' => ['Online consultations cannot be booked yet.']]);
        }
        // An app that shows no terms cannot book where the clinic has rules of its own: the patient would not see them (design section 8).
        if ($acceptedTerms === null && $this->slots->clinicHasOwnRules($slot, $now)) {
            throw new InvalidAppointmentTransition('Please update the app to book at this clinic.', 'update_required');
        }
        if ($membershipId !== null) {
            $this->assertBelowLimits(Appointment::query()->where('payer_type', 'HMO'), $actor, $hold->patient_profile_id,
                'hmo.limits', 'reservation_id', 'HMO appointments', 'Cancel one or pay for this one yourself.');
        }
        $covered = $membershipId === null ? null : $this->coverage->prepare($membershipId, $hold->patient_profile_id, $slot->doctorProfileId,
            (string) $slot->clinicLocationId, $slot->consultationType, $slot->startsAt->setTimezone($slot->timezone)->toDateString());
        // The clinic's settings count only for a patient who accepted them.
        $accepted = null;
        if ($acceptedTerms !== null) {
            $accepted = $this->terms->for($slot, $hold->patient_profile_id, $covered !== null, $now);
            if ($accepted === null || ! hash_equals($accepted->hash, $acceptedTerms)) {
                throw new InvalidAppointmentTransition('The terms of this booking changed. Please read them again.', 'terms_changed');
            }
        }
        $option = $accepted?->option($choice);
        if ($choice !== PaymentChoice::FullOnline && $option === null) {
            throw ValidationException::withMessages(['payment_choice' => [$choice === PaymentChoice::Clinic ? 'This visit cannot be paid at the clinic.' : 'This visit cannot be paid that way.']]);
        }
        if ($choice === PaymentChoice::Clinic) {
            // A booking whose fee staff waived is not among them, as a paid one is not (increment 12).
            $this->assertBelowLimits(Appointment::query()->whereExists(fn ($terms) => $terms->from('appointment_terms')
                ->whereColumn('appointment_terms.appointment_id', 'appointments.id')->where('payment_choice', PaymentChoice::Clinic->value)),
                $actor, $hold->patient_profile_id, 'appointments.unpaid_limits', 'payment_choice', 'appointments to pay at the clinic', 'Cancel one, or pay for this one online.');
        }
        $policy = $this->policy($slot->policy);
        if ($accepted !== null) {
            $policy['free_cancellation_hours'] = $accepted->freeCancellationHours;
        }
        $approvalMode = $option->approvalMode ?? $accepted?->approvalMode;
        // Nothing to pay online: an HMO visit, a free one, or one to be paid at the clinic.
        $unpaid = $covered !== null || $slot->feeAmount === 0 || $choice === PaymentChoice::Clinic;
        // Set at once only where nothing is paid online first: the appointment holds the time until the clinic answers. A paid one's time to
        // answer starts when its payment is captured (PayableAppointmentsService).
        $confirmBy = $approvalMode === 'MANUAL' && $unpaid ? $accepted?->confirmBy : null;
        $status = match (true) {
            $confirmBy !== null => AppointmentStatus::PendingConfirmation,
            $unpaid => AppointmentStatus::Confirmed,
            default => AppointmentStatus::PendingPayment,
        };

        $appointment = new Appointment;
        $appointment->forceFill([
            'reference_code' => $this->referenceCode(),
            'patient_profile_id' => $hold->patient_profile_id,
            'booked_by_user_id' => $actor->id,
            'doctor_profile_id' => $slot->doctorProfileId,
            'clinic_location_id' => $slot->clinicLocationId,
            'doctor_service_id' => $slot->serviceId,
            'doctor_service_mode_id' => $slot->serviceModeId,
            'doctor_availability_slot_id' => $slot->id,
            'consultation_type' => $slot->consultationType,
            'starts_at' => $slot->startsAt,
            'ends_at' => $slot->endsAt,
            'timezone' => $slot->timezone,
            'status' => $status->value,
            'confirm_by' => $confirmBy,
            'payer_type' => $covered === null ? 'SELF_PAY' : 'HMO',
            'hmo_membership_id' => $covered?->membershipId,
            'fee_amount' => $slot->feeAmount,
            'currency' => $slot->currency,
            // A clinic that approves by hand gets its time to answer when the payment arrives: by the rules the patient accepted, kept here.
            'policy_snapshot' => $approvalMode !== 'MANUAL' ? $policy : $policy + [
                'confirmation_hold_hours' => (int) $slot->policy['confirmation_hold_hours'],
                'min_booking_notice_minutes' => (int) $slot->policy['min_booking_notice_minutes'],
            ],
            'version' => 1,
        ])->save();

        if ($covered !== null) {
            $checkId = $this->coverage->open($covered, $appointment->id, null, $slot->doctorProfileId, (string) $slot->clinicLocationId);
            $appointment->forceFill(['hmo_coverage_check_id' => $checkId])->save();
        }
        $hold->forceFill(['appointment_id' => $appointment->id, 'status' => $status === AppointmentStatus::PendingPayment ? 'ACTIVE' : 'CONVERTED'])->save();
        $this->slots->markBooked($slot->id);
        $this->participants($appointment, $actor);
        $this->states->opened($appointment, $actor, 'PATIENT');
        if ($accepted !== null) {
            $this->recordTerms($appointment, $accepted, $option, (string) $approvalMode);
        }
        $this->notices->booked($appointment, $approvalMode === 'MANUAL');

        return $appointment;
    }

    private function recordTerms(Appointment $appointment, SlotTerms $terms, ?PaymentOption $option, string $approvalMode): void
    {
        $values = [
            'consultation_fee' => $terms->consultationFee, 'reservation_fee' => $terms->reservationFee, 'deductible' => $terms->deductible,
            'total_due' => $terms->totalDue, 'online_due' => $option->onlineDue ?? 0, 'currency' => $terms->currency,
            'payment_choice' => $option?->choice->value, 'approval_mode' => $approvalMode,
            'cancellation_rule' => $terms->cancellationRule, 'free_cancellation_hours' => $terms->freeCancellationHours,
            'noshow_refund_percent' => $terms->noShowRefundPercent, 'late_grace_minutes' => $terms->lateGraceMinutes,
        ];
        DB::table('appointment_terms')->insert(['appointment_id' => $appointment->id, ...$values, 'policy_ids' => json_encode($terms->policyIds),
            'followup_proof_appointment_id' => $terms->followUpProofId]);
        $clinicId = ClinicLocation::whereKey($appointment->clinic_location_id)->value('clinic_id');
        $this->audit->record('appointments.terms_accepted', 'appointment', $appointment->id, $values, clinicId: $clinicId);
        if ($terms->followUpReduction > 0) {
            $waiver = ['source' => 'POLICY', 'reason_code' => 'FOLLOW_UP', 'amount_waived' => $terms->followUpReduction];
            DB::table('reservation_fee_waivers')->insert(['appointment_id' => $appointment->id, ...$waiver, 'policy_id' => $terms->followUpPolicyId]);
            $this->audit->record('appointments.fee_waived', 'appointment', $appointment->id, $waiver, clinicId: $clinicId);
        }
    }

    /**
     * Upcoming visits of one kind that hold a doctor's time with nothing paid, per patient and per booking account (own and dependants').
     *
     * @param  Builder<Appointment>  $kind
     * @param  string  $limits  config key holding `upcoming_per_patient` and `upcoming_per_account`
     */
    private function assertBelowLimits(Builder $kind, User $actor, string $patientProfileId, string $limits, string $field, string $what, string $instead): void
    {
        $upcoming = $kind->where('starts_at', '>', CarbonImmutable::now())
            ->whereIn('status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()));
        foreach (['patient_profile_id' => [$patientProfileId, 'upcoming_per_patient'], 'booked_by_user_id' => [$actor->id, 'upcoming_per_account']] as $column => [$id, $limit]) {
            $max = (int) config("{$limits}.{$limit}");
            if ((clone $upcoming)->where($column, $id)->count() >= $max) {
                $who = $column === 'patient_profile_id' ? 'This patient already has' : 'Your account already has';
                throw ValidationException::withMessages([$field => ["{$who} {$max} upcoming {$what}. {$instead}"]]);
            }
        }
    }

    /**
     * @param  array<string, int|null>  $resolved
     * @return array<string, int>
     */
    private function policy(array $resolved): array
    {
        $snapshot = [];
        foreach ((array) config('appointments.policy_defaults') as $field => $default) {
            $snapshot[(string) $field] = (int) ($resolved[$field] ?? $default);
        }

        return $snapshot;
    }

    private function participants(Appointment $appointment, User $actor): void
    {
        $own = DB::table('patient_profiles')->where('id', $appointment->patient_profile_id)->value('user_id');
        $doctor = DB::table('doctor_profiles')->where('id', $appointment->doctor_profile_id)->value('user_id');
        $rows = [];
        foreach ([[$own, 'PATIENT'], [$own === $actor->id ? null : $actor->id, 'GUARDIAN'], [$doctor, 'DOCTOR']] as [$userId, $role]) {
            if (is_string($userId) && ! isset($rows[$userId])) {
                $rows[$userId] = ['id' => (string) Str::uuid7(), 'appointment_id' => $appointment->id, 'user_id' => $userId,
                    'participant_role' => $role, 'added_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        DB::table('appointment_participants')->insert(array_values($rows));
    }

    private function referenceCode(): string
    {
        // 31^8 codes; the unique index is the authority, and a collision answers 409 (try again with a new hold request).
        $code = 'MC';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
