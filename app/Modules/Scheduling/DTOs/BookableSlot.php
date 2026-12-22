<?php

namespace App\Modules\Scheduling\DTOs;

use Carbon\CarbonImmutable;

/**
 * A slot locked and revalidated for booking, with the server-side price and the booking rules in force. `policy` holds
 * free_cancellation_hours, late_grace_minutes, noshow_refund_percent and doctor_cancel_refund_percent (null = no policy row sets it).
 */
final readonly class BookableSlot
{
    /** @param array<string, int|null> $policy */
    public function __construct(
        public string $id,
        public string $doctorProfileId,
        public ?string $clinicLocationId,
        public string $serviceModeId,
        public string $serviceId,
        public string $consultationType,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public string $timezone,
        public int $feeAmount,
        public string $currency,
        public array $policy,
        /** D-10: how long a booking may wait for a clinic's answer, and the booking notice that caps it. */
        public int $confirmationHoldHours,
        public int $minBookingNoticeMinutes,
    ) {}
}
