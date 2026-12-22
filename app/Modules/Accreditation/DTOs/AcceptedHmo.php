<?php

namespace App\Modules\Accreditation\DTOs;

final class AcceptedHmo
{
    public function __construct(
        public readonly string $hmoId,
        public readonly ?string $clinicLocationId,
        public readonly string $consultationType,
        public readonly string $effectiveFrom,
        public readonly ?string $effectiveUntil,
    ) {}
}
