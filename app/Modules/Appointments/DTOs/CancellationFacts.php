<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\CancellationParty;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\RefundEligibility;
use Carbon\CarbonImmutable;

/** What someone deciding the money of a cancellation may know: codes and times only, never free text or health data. */
final readonly class CancellationFacts
{
    public function __construct(
        public ?CancellationParty $cancelledBy,
        public ?CancellationReason $reason,
        public ?CarbonImmutable $cancelledAt,
        public CarbonImmutable $startsAt,
        public string $timezone,
        public ?RefundEligibility $eligibility,
        /** doctor_cancel_refund_percent of the booking's policy snapshot (config default when the snapshot lacks it). */
        public int $doctorCancelRefundPercent,
    ) {}
}
