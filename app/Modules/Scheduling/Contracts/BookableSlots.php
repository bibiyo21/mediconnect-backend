<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\DTOs\BookingPolicy;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;

/**
 * What booking needs from Scheduling (increment 6.1). Scheduling owns the slot projection; Appointments changes it only through here.
 * Every method that locks or writes must run inside the caller's transaction.
 */
interface BookableSlots
{
    /**
     * The platform setting that turns the clinics' booking settings on (booking fees increment 5). Off unless it is the boolean true: then
     * no booking reads a clinic's settings and the clinic API takes no cancellation hours.
     */
    public const SWITCH = 'booking.clinic_settings_enabled';

    public function bookingSettingsEnabled(): bool;

    /**
     * lockForBooking() without the lock, to show a patient the terms of a held time.
     *
     * @throws SlotUnavailable
     */
    public function describe(string $slotId, ?CarbonImmutable $at = null): BookableSlot;

    /**
     * The clinic's booking settings for this slot at $at; null while the switch is off.
     *
     * @throws SlotUnavailable the slot's location and service mode do not belong together
     */
    public function bookingPolicy(BookableSlot $slot, ?CarbonImmutable $at = null): ?BookingPolicy;

    /**
     * True while the switch is on and the clinic has its own rule, in force at $at, on how this time is booked or paid.
     */
    public function clinicHasOwnRules(BookableSlot $slot, CarbonImmutable $at): bool;

    /**
     * Locks the slot row FOR UPDATE and revalidates it against current PostgreSQL state (still generated from the schedule, doctor and
     * service still active, not yet started). The price comes from the slot's current service, never from a client. The booking rules are
     * those in force at $at (now when null): a booking passes one time here and to bookingPolicy().
     *
     * @throws SlotUnavailable
     */
    public function lockForBooking(string $slotId, ?CarbonImmutable $at = null): BookableSlot;

    /**
     * Holds a time for a new time proposed on a booked appointment (D-22b), with the checks of any hold. The hold ends at the earliest of
     * $notAfter, half way to the last moment the new time could still be booked (its start less the booking notice), and the current start
     * less that notice (the current start itself once inside the notice). So an unanswered time reopens while others can still book it.
     * It does not count towards the patient's own holds.
     *
     * @return array{id: string, expires_at: CarbonImmutable}
     *
     * @throws SlotUnavailable
     */
    public function holdForProposal(string $slotId, string $patientProfileId, string $appointmentId, User $actor, CarbonImmutable $notAfter, CarbonImmutable $currentStartsAt): array;

    public function markBooked(string $slotId): void;

    /**
     * Until when a clinic that approves by hand may answer, counted from $from, the moment it can (HAG-169): $holdHours later, or later
     * still until the location has been open for an hour since $from (less the doctor's clinic closures), and never past $startsAt less the booking notice. Null when the time
     * left does not give it that open hour: the time cannot then be booked there. A null location counts every hour as open.
     */
    public function answerDeadline(string $doctorProfileId, ?string $clinicLocationId, CarbonImmutable $from, CarbonImmutable $startsAt, int $holdHours, int $noticeMinutes): ?CarbonImmutable;

    /**
     * For a payment that arrived after its hold was lost (D-10): locks the slot of this doctor, mode and time when it is still offered
     * and no live hold overlaps it. Null when the time can no longer be given back.
     */
    public function reclaim(string $doctorProfileId, string $serviceModeId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): ?string;

    /** How long a hold may be extended, once, while its payment is at the gateway (D-10). */
    public function holdExtensionMinutes(string $doctorProfileId, ?string $clinicLocationId, string $serviceModeId): int;

    /**
     * Slots return to OPEN when no live appointment and no active hold uses them any more; the availability cache of those doctors is
     * dropped after commit.
     *
     * @param  list<string>  $slotIds
     */
    public function release(array $slotIds): void;
}
