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
    ) {}
}
