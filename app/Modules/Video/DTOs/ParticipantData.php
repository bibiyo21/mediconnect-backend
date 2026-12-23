<?php

namespace App\Modules\Video\DTOs;

use Carbon\CarbonImmutable;

/** One person in one room. The id is ours and opaque: no name, contact or clinical data goes to the provider. */
final readonly class ParticipantData
{
    /** @param 'DOCTOR'|'PATIENT'|'GUARDIAN' $role */
    public function __construct(
        public string $participantId,
        public string $role,
        public CarbonImmutable $expiresAt,
    ) {}
}
