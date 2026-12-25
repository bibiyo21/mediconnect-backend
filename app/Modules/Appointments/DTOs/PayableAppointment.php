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
        /** The clinic of an in-person booking (null online) and the doctor's service: the scopes a commission rule can name. */
        public ?string $clinicId = null,
        public ?string $doctorServiceId = null,
        /** What is to be paid online: the whole fee, or the reservation fee alone. */
        public int $onlineDue = 0,
    ) {}
}
