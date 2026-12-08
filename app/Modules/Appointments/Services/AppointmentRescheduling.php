<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Moves a CONFIRMED appointment onto the caller's new hold (increment 6.3, architecture.md §8.3 and §8.5). The same row keeps its fee and
 * booking rules; no money moves. One transaction takes the new time and gives up the old one, so a refusal leaves the old time in place.
 * Lock order: hold, appointment, slot. appointments_doctor_no_overlap has the last word.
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
    ) {}

    /**
     * Whether this appointment, as it is now, may be moved by its patient. The new time is judged separately.
     *
     * @return array{0: string, 1: string}|null reason code and message when it may not
     */
    public static function refusal(Appointment $appointment): ?array
    {
        if ($appointment->status !== AppointmentStatus::Confirmed->value) {
            return ['reschedule_not_confirmed', 'Only a confirmed appointment can be moved.'];
        }
        $now = CarbonImmutable::now();
        if ($appointment->starts_at->lte($now)) {
            return ['reschedule_started', 'This appointment has started. Please speak to the clinic.'];
        }
        // Without this, a paid booking could be moved far ahead and then cancelled for a full refund (D-22). A flagged one already earns
        // that refund (D-22a); only provider and platform changes set the flag.
        $hours = (int) ($appointment->policy_snapshot['free_cancellation_hours'] ?? config('appointments.policy_defaults.free_cancellation_hours'));
        if ($appointment->fee_amount > 0 && ! $appointment->getAttribute('needs_rescheduling') && $now->gt($appointment->starts_at->subHours($hours))) {
            return ['reschedule_window_closed', "A paid appointment can be moved up to {$hours} hours before it starts. Please speak to the clinic."];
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
        $hold = AppointmentSlotReservation::query()->whereKey($reservationId)->where('booked_by_user_id', $actor->id)->lockForUpdate()->first();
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
        $expiresAt = CarbonImmutable::parse((string) $hold->getAttribute('expires_at'));
        if ($hold->status !== 'ACTIVE' || $expiresAt->lte(CarbonImmutable::now()) || $hold->appointment_id !== null || $hold->doctor_availability_slot_id === null) {
            throw new SlotUnavailable('Your hold on this time has ended or was already used. Please choose a time again.');
        }

        $slot = $this->slots->lockForBooking($hold->doctor_availability_slot_id);
        $this->assertSameTerms($appointment, $slot);

        $oldSlotId = $appointment->getAttribute('doctor_availability_slot_id');
        $this->states->moved($appointment, $slot, $actor);
        $hold->forceFill(['appointment_id' => $appointment->id, 'status' => 'CONVERTED'])->save();
        $this->slots->markBooked($slot->id);
        if (is_string($oldSlotId)) {
            $this->slots->release([$oldSlotId]);
        }
        $this->notices->rescheduled($appointment);

        return $appointment;
    }

    /** 404 without any standing, 403 for someone who may only read it; a doctor or clinic who may reschedule is told it is not offered yet. */
    private function assertPatient(User $actor, Appointment $appointment): void
    {
        $party = $this->access->party($actor, $appointment, 'appointments.reschedule');
        if ($party === null) {
            $sees = $this->access->party($actor, $appointment, 'appointments.view') !== null;
            abort($sees ? 403 : 404, $sees ? 'You are not allowed to do this.' : 'Appointment not found.');
        }
        if ($party !== CancellationParty::Patient) {
            throw new InvalidAppointmentTransition('Only the patient or their guardian can move an appointment for now.', 'reschedule_patient_only');
        }
    }

    private function assertSameTerms(Appointment $appointment, BookableSlot $slot): void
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
