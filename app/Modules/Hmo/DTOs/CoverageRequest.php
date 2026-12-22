<?php

namespace App\Modules\Hmo\DTOs;

/** A membership that passed the booking checks (§15 steps 2-6), with the row lock held by the caller's transaction. */
final class CoverageRequest
{
    public function __construct(public readonly string $membershipId,
        public readonly string $patientProfileId, public readonly ?bool $loaRequired,
        public readonly ?string $cardLast4, public readonly ?string $planName, public readonly ?string $validFrom, public readonly ?string $validUntil) {}
}
