<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

/** What Payments may know about an appointment: money, state and ids. No patient or clinical details. */
final readonly class PayableAppointment
{
    public function __construct(
        public string $id,
        public string $doctorProfileId,
        public AppointmentStatus $status,
        public int $feeAmount,
        public string $currency,
        public ?CarbonImmutable $holdExpiresAt,
    ) {}
}
