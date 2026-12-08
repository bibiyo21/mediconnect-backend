<?php

namespace App\Modules\Scheduling\Contracts;

use Carbon\CarbonImmutable;

/** Whether the doctor's current schedule still offers a booked time (D-22a: has the provider's change been undone?). */
interface OfferedTimes
{
    /**
     * True only when no active blocking exception overlaps the time and the slot generator, run on current data, produces exactly this
     * appointment time (service mode, place, start and end). The availability projection is not read: it may lag the change.
     */
    public function offers(string $doctorProfileId, string $serviceModeId, ?string $clinicLocationId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $timezone): bool;
}
