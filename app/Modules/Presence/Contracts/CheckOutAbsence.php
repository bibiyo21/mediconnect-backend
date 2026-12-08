<?php

namespace App\Modules\Presence\Contracts;

use Carbon\CarbonImmutable;

/** Whether a check-out still keeps the doctor away from a booked in-person time (D-22a: has the check-out been undone?). */
interface CheckOutAbsence
{
    /**
     * True when the doctor checked out of the location before the appointment ends, on a local day on or after the one it starts on (the same
     * rows a check-out flags, midnight crossings included), and has not checked in there again. A system check-out counts for the day the
     * session started, as the check-out itself does.
     */
    public function stillAway(string $doctorProfileId, string $clinicLocationId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $timezone): bool;
}
