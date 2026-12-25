<?php

namespace App\Modules\Appointments\DTOs;

use App\Modules\Appointments\Enums\PaymentChoice;

/** One way to pay that the patient may choose. Amounts in centavos; the two add up to the total. */
final readonly class PaymentOption
{
    public function __construct(
        public PaymentChoice $choice,
        public int $onlineDue,
        public int $atClinicDue,
        /** `AUTO` or `MANUAL` for paying at the clinic, and `MANUAL` for every way where the clinic approves by hand; null takes the booking's. */
        public ?string $approvalMode = null,
    ) {}
}
