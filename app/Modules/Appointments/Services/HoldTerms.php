<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Models\AppointmentSlotReservation;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;

/** The terms of the time a user holds, for the same people and the same holds that could book it. Reads only; nothing is locked. */
final class HoldTerms
{
    public function __construct(
        private readonly BookableSlots $slots,
        private readonly AppointmentAccess $access,
        private readonly SlotTermsResolver $terms,
    ) {}

    /**
     * 404 when the hold is not the user's to book, or the platform switch is off.
     *
     * @return array{terms: SlotTerms, payer_type: string, starts_at: CarbonImmutable, hold_expires_at: CarbonImmutable}
     *
     * @throws SlotUnavailable the hold ended or was used, or the time can no longer be booked
     */
    public function for(string $reservationId, User $actor, string $payerType): array
    {
        abort_unless($this->slots->bookingSettingsEnabled(), 404);
        $hold = AppointmentSlotReservation::query()->whereKey($reservationId)->where('booked_by_user_id', $actor->id)->first();
        abort_if($hold === null || ! $this->access->mayActForPatient($actor, $hold->patient_profile_id), 404, 'Hold not found.');

        $expiresAt = CarbonImmutable::parse((string) $hold->getAttribute('expires_at'));
        $now = CarbonImmutable::now();
        if ($hold->status !== 'ACTIVE' || $expiresAt->lte($now) || $hold->doctor_availability_slot_id === null || $hold->appointment_id !== null) {
            throw new SlotUnavailable('Your hold on this time has ended. Please choose a time again.');
        }
        $slot = $this->slots->describe($hold->doctor_availability_slot_id, $now);
        $terms = $this->terms->for($slot, $hold->patient_profile_id, $payerType === 'HMO', $now);
        abort_if($terms === null, 404);

        return ['terms' => $terms, 'payer_type' => $payerType, 'starts_at' => $slot->startsAt, 'hold_expires_at' => $expiresAt];
    }
}
