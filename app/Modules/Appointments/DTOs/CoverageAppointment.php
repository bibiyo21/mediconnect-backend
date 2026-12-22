<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

/** An appointment as a coverage decision sees it, read under its row lock. */
final class CoverageAppointment
{
    public function __construct(
        public readonly string $id,
        public readonly string $patientProfileId,
        public readonly AppointmentStatus $status,
        public readonly int $feeAmount,
        public readonly string $currency,
        public readonly CarbonImmutable $startsAt,
        /** The end of the confirmation hold; null when it already ended. */
        public readonly ?CarbonImmutable $holdExpiresAt,
    ) {}

    /** Still waiting for coverage, with its time still held. */
    public function awaitsCoverage(): bool
    {
        return $this->status === AppointmentStatus::PendingConfirmation && $this->holdExpiresAt !== null
            && $this->holdExpiresAt->gt(CarbonImmutable::now()) && $this->startsAt->gt(CarbonImmutable::now());
    }
}
