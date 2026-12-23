<?php

namespace App\Modules\Video\DTOs;

/** A verified provider event: identifiers and a type only. */
final readonly class VideoEvent
{
    public function __construct(
        public string $eventId,
        public string $type,
        public ?string $providerRoomId,
        public ?string $participantId,
    ) {}
}
