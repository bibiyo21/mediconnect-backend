<?php

namespace App\Modules\Appointments\DTOs;

use Carbon\CarbonImmutable;

/** What Payments needs to take a clinic's record of money paid at its desk (7C). Ids, state and dates only: no patient or HMO details. */
final readonly class ClinicVisit
{
    public function __construct(
        public ?string $clinicId,
        public ?string $locationId,
        /** `HMO` payer whose coverage was REJECTED or UNAVAILABLE. */
        public bool $selfPayAtClinic,
        public bool $selfPayConsented,
        /** Null until the visit is COMPLETED. */
        public ?CarbonImmutable $completedAt,
        /** The account that made the booking: it never records this visit's payment. */
        public string $bookedByUserId,
    ) {}
}
