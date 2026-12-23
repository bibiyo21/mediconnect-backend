<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;

/** A verified provider event: identifiers, a type and when the provider says it happened. */
final readonly class VideoEvent
{
    public function __construct(
        public string $eventId,
        public string $type,
        public ?string $providerRoomId,
        public ?string $participantId,
        public CarbonImmutable $occurredAt,
        public ?string $providerSessionId,
    ) {}
}
