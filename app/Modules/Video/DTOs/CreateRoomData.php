<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** The name is random and says nothing about the visit or the people. It is made here and nowhere else. */
final readonly class CreateRoomData
{
    private function __construct(
        public string $name,
        public CarbonImmutable $opensAt,
        public CarbonImmutable $closesAt,
    ) {}

    public static function open(CarbonImmutable $opensAt, CarbonImmutable $closesAt): self
    {
        return new self(Str::lower(Str::random(32)), $opensAt, $closesAt);
    }
}
