<?php

namespace App\Modules\Payments\DTOs;

use App\Modules\Payments\Enums\PaymentMethod;
use Carbon\CarbonImmutable;

/** Everything a gateway is told. No names, contacts, doctor, service or anything about health. */
final readonly class PaymentOrder
{
    public function __construct(
        public string $reference,
        public int $amount,
        public string $currency,
        public PaymentMethod $method,
        public CarbonImmutable $expiresAt,
        /** Where the provider sends the payer afterwards: from server configuration only. Arriving there proves nothing. */
        public ?string $returnUrl = null,
    ) {}
}
