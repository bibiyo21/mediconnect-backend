<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;

/** The name is random and says nothing about the visit or the people. */
final readonly class CreateRoomData
{
    public function __construct(
        public string $name,
        public CarbonImmutable $opensAt,
        public CarbonImmutable $closesAt,
    ) {}
}
