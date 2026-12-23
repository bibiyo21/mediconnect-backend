<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/** A join credential: hand it to the one caller, keep no copy, write it nowhere. */
final readonly class ParticipantToken
{
    public function __construct(
        #[SensitiveParameter] public string $token,
        public CarbonImmutable $expiresAt,
    ) {}
}
