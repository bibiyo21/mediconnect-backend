<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;

/**
 * What booking needs from Scheduling (increment 6.1). Scheduling owns the slot projection; Appointments changes it only through here.
 * Every method must run inside the caller's transaction.
 */
interface BookableSlots
{
    /**
     * Locks the slot row FOR UPDATE and revalidates it against current PostgreSQL state (still generated from the schedule, doctor and
     * service still active, not yet started). The price comes from the slot's current service, never from a client.
     *
     * @throws SlotUnavailable
     */
    public function lockForBooking(string $slotId): BookableSlot;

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
     * For a payment that arrived after its hold was lost (D-10): locks the slot of this doctor, mode and time when it is still offered
     * and no live hold overlaps it. Null when the time can no longer be given back.
     */
    public function reclaim(string $doctorProfileId, string $serviceModeId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): ?string;

    /** How long a new hold lasts while the patient pays (D-10). */
    public function holdMinutes(string $doctorProfileId, ?string $clinicLocationId, string $serviceModeId): int;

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
