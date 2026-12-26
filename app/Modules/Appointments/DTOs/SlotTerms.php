<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\PaymentChoice;
use Carbon\CarbonImmutable;

/**
 * The terms in force for booking one slot: what `BookingTerms` calculates, cut to what a booking can do today, with the cancellation hours
 * the booking will get. `hash` stands for every value a patient accepts; the same terms give the same hash.
 */
final readonly class SlotTerms
{
    /**
     * @param  list<PaymentOption>  $options  only the ways to pay that a booking can take today; `FULL_ONLINE` among them unless empty
     * @param  list<string>  $policyIds
     * @param  CarbonImmutable|null  $confirmBy  set when some booking on these terms would wait for the clinic; not part of the hash, it moves with the clock
     */
    public function __construct(
        public int $consultationFee,
        public int $reservationFee,
        public bool $deductible,
        public int $totalDue,
        public array $options,
        public string $currency,
        public string $approvalMode,
        public string $cancellationRule,
        public int $freeCancellationHours,
        public array $policyIds,
        public string $hash,
        public ?CarbonImmutable $confirmBy = null,
        /** What the follow-up rule took off the reservation fee; 0 when it took nothing. */
        public int $followUpReduction = 0,
        /** The completed visit that proved the follow-up; set only when the rule changed the terms. */
        public ?string $followUpProofId = null,
        public ?string $followUpPolicyId = null,
        /** The share of the reservation fee a missed visit gets back, and how long after the start it counts as missed (increment 10). */
        public int $noShowRefundPercent = 0,
        public int $lateGraceMinutes = 0,
    ) {}

    /** The way to pay the patient chose; null when these terms do not offer it (a free or an HMO visit offers none). */
    public function option(PaymentChoice $choice): ?PaymentOption
    {
        return array_find($this->options, fn (PaymentOption $option) => $option->choice === $choice);
    }
}
