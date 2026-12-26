<?php

namespace App\Modules\Appointments\DTOs;

use Carbon\CarbonImmutable;

/** A visit as a clinic-payment list shows it: references, time and fee. No patient or HMO data. */
final readonly class ClinicVisitRow
{
    public function __construct(
        public string $appointmentId,
        public string $referenceCode,
        public ?string $clinicLocationId,
        public string $doctorProfileId,
        public CarbonImmutable $startsAt,
        public string $timezone,
        public int $feeAmount,
        public string $currency,
        /** NOT_RECORDED, NO_CONSENT or NOT_COMPLETED on the follow-up list; null elsewhere. */
        public ?string $missingGroup = null,
        /** On the balance-due list only: what is due at the desk in all, what has been recorded as paid and what a lawful discount took off, in minor units. */
        public ?int $deskDue = null,
        public ?int $deskCollected = null,
        public ?int $deskDiscounted = null,
    ) {}
}
