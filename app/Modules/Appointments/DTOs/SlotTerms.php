<?php

namespace App\Modules\Appointments\DTOs;

use Carbon\CarbonImmutable;

/**
 * The terms in force for booking one slot: what `BookingTerms` calculates, cut to what a booking can do today, with the cancellation hours
 * the booking will get. `hash` stands for every value a patient accepts; the same terms give the same hash.
 */
final readonly class SlotTerms
{
    /**
     * @param  list<PaymentOption>  $options  only the ways to pay that a booking can take today
     * @param  list<string>  $policyIds
     * @param  CarbonImmutable|null  $confirmBy  set when the booking would wait for the clinic; not part of the hash, it moves with the clock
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
    ) {}

    /** What a booking on these terms pays online; 0 when nothing is due there. */
    public function onlineDue(): int
    {
        return $this->options === [] ? 0 : $this->options[0]->onlineDue;
    }
}
