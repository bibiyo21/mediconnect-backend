<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;

/** One person in one room. `participantId` is `video_participants.id`, never the user id: no name, contact or clinical data goes to the provider. */
final readonly class ParticipantData
{
    /** @param 'DOCTOR'|'PATIENT'|'GUARDIAN' $role */
    public function __construct(
        public string $participantId,
        public string $role,
        public CarbonImmutable $expiresAt,
    ) {}
}
