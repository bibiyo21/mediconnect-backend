<?php

namespace App\Modules\Video\Contracts;

use Carbon\CarbonImmutable;

/**
 * The room records in our own tables (increment 8-2). The provider is not called here: the room is made at the provider when someone first
 * joins (8-3), idempotently by the random name stored as `provider_room_id`.
 */
interface VideoRooms
{
    /** Records the room of a consultation and returns its id. */
    public function open(string $consultationId, CarbonImmutable $opensAt, CarbonImmutable $closesAt): string;

    public function reschedule(string $consultationId, CarbonImmutable $opensAt, CarbonImmutable $closesAt): void;

    /** Safe to repeat. */
    public function end(string $consultationId): void;
}
