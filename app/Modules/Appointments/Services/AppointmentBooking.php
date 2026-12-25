<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\AppointmentStatus;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns the caller's ACTIVE hold into an in-person appointment, self-pay or HMO (architecture.md §8.3). Lock order: account and patient
 * (HMO only), hold, then slot. PostgreSQL decides: appointments_doctor_no_overlap refuses a double booking even if every check above it
 * is wrong.
 *
 * A priced self-pay booking is PENDING_PAYMENT and keeps its hold ACTIVE until it is paid (Payments) or the hold expires; a free one is
 * CONFIRMED at once, or PENDING_CONFIRMATION when the accepted terms say the clinic approves by hand (booking fees increment 6). An HMO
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
     */
    public function book(string $reservationId, User $actor, ?string $membershipId = null, ?string $acceptedTerms = null): Appointment
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->create($reservationId, $actor, $membershipId, $acceptedTerms));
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

    private function create(string $reservationId, User $actor, ?string $membershipId, ?string $acceptedTerms): Appointment
    {
        // HMO visits hold a doctor's time unpaid, so their count is capped. Locks first, as SlotHolds does, so parallel bookings are counted one by one.
        $patient = $membershipId === null ? null : AppointmentSlotReservation::query()->whereKey($reservationId)->where('booked_by_user_id', $actor->id)->value('patient_profile_id');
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
        if ($membershipId !== null) {
            $this->assertMayBookOnHmo($actor, $hold->patient_profile_id);
        }
        $covered = $membershipId === null ? null : $this->coverage->prepare($membershipId, $hold->patient_profile_id, $slot->doctorProfileId,
            (string) $slot->clinicLocationId, $slot->consultationType, $slot->startsAt->setTimezone($slot->timezone)->toDateString());
        // The clinic's settings count only for a patient who accepted them; anyone else books as before.
        $accepted = null;
        if ($acceptedTerms !== null) {
            $accepted = $this->terms->for($slot, $covered !== null, $now);
            if ($accepted === null || ! hash_equals($accepted->hash, $acceptedTerms)) {
                throw new InvalidAppointmentTransition('The terms of this booking changed. Please read them again.', 'terms_changed');
            }
        }
        $policy = $this->policy($slot->policy);
        if ($accepted !== null) {
            $policy['free_cancellation_hours'] = $accepted->freeCancellationHours;
        }
        // Set only for a free self-pay visit of a clinic that approves by hand: the time is held by the appointment until it answers.
        $confirmBy = $accepted?->confirmBy;
        // Nothing to wait for: an HMO visit, or a free one.
        $status = match (true) {
            $confirmBy !== null => AppointmentStatus::PendingConfirmation,
            $covered !== null || $slot->feeAmount === 0 => AppointmentStatus::Confirmed,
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
            'policy_snapshot' => $policy,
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
            $this->recordTerms($appointment, $accepted);
        }
        $this->notices->booked($appointment);

        return $appointment;
    }

    private function recordTerms(Appointment $appointment, SlotTerms $terms): void
    {
        $values = [
            'consultation_fee' => $terms->consultationFee, 'reservation_fee' => $terms->reservationFee, 'deductible' => $terms->deductible,
            'total_due' => $terms->totalDue, 'online_due' => $terms->onlineDue(), 'currency' => $terms->currency,
            'payment_choice' => ($terms->options[0] ?? null)?->choice->value, 'approval_mode' => $terms->approvalMode,
            'cancellation_rule' => $terms->cancellationRule, 'free_cancellation_hours' => $terms->freeCancellationHours,
        ];
        DB::table('appointment_terms')->insert(['appointment_id' => $appointment->id, ...$values, 'policy_ids' => json_encode($terms->policyIds)]);
        $this->audit->record('appointments.terms_accepted', 'appointment', $appointment->id, $values,
            clinicId: ClinicLocation::whereKey($appointment->clinic_location_id)->value('clinic_id'));
    }

    /** Upcoming HMO visits, per patient and per booking account (own and dependants'). */
    private function assertMayBookOnHmo(User $actor, string $patientProfileId): void
    {
        $upcoming = Appointment::query()->where('payer_type', 'HMO')->where('starts_at', '>', CarbonImmutable::now())
            ->whereIn('status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()));
        foreach (['patient_profile_id' => [$patientProfileId, 'upcoming_per_patient'], 'booked_by_user_id' => [$actor->id, 'upcoming_per_account']] as $column => [$id, $limit]) {
            $max = (int) config("hmo.limits.{$limit}");
            if ((clone $upcoming)->where($column, $id)->count() >= $max) {
                $who = $column === 'patient_profile_id' ? 'This patient already has' : 'Your account already has';
                throw ValidationException::withMessages(['reservation_id' => ["{$who} {$max} upcoming HMO appointments. Cancel one or pay for this one yourself."]]);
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
