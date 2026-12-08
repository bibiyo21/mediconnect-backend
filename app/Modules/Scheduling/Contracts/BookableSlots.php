<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;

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

    public function markBooked(string $slotId): void;

    /**
     * Slots return to OPEN when no live appointment and no active hold uses them any more; the availability cache of those doctors is
     * dropped after commit.
     *
     * @param  list<string>  $slotIds
     */
    public function release(array $slotIds): void;
}
