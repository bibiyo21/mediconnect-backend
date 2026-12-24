<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\PaymentChoice;

/** What one booking would cost and how it may be paid. Money in centavos. */
final readonly class BookingTerms
{
    /**
     * @param  int  $reservationFee  what is charged after the follow-up rule; 0 = no fee, waived, or not applied
     * @param  int  $reduction  what the follow-up rule took off the standard reservation fee
     * @param  bool  $deductible  whether the reservation fee is part of the consultation fee; true when there is no fee
     * @param  list<PaymentOption>  $options  empty when there is nothing to choose (HMO, or a consultation without a price)
     */
    public function __construct(
        public int $consultationFee,
        public int $reservationFee,
        public int $reduction,
        public bool $deductible,
        public int $totalDue,
        public array $options,
    ) {}

    public function option(PaymentChoice $choice): ?PaymentOption
    {
        return array_find($this->options, fn (PaymentOption $option) => $option->choice === $choice);
    }
}
