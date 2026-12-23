<?php

namespace App\Modules\Video\DTOs;

/** What the provider says about a room now. */
final readonly class VideoSessionStatus
{
    /** @param list<string> $participantIds who is connected */
    public function __construct(
        public bool $ended,
        public array $participantIds,
    ) {}
}
