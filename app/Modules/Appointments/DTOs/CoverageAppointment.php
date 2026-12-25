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
        public readonly CarbonImmutable $startsAt,
        public readonly string $timezone,
        public readonly string $bookedByUserId,
    ) {}

    /** Coverage can be answered, and paying yourself agreed to, until the visit ends. */
    public function isOpen(): bool
    {
        return in_array($this->status, [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::InProgress, AppointmentStatus::Interrupted], true);
    }
}
