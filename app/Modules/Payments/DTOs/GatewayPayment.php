<?php

namespace App\Modules\Payments\DTOs;

use App\Modules\Payments\Enums\PaymentStatus;

/** The gateway's own answer about one payment: the only source of "paid". */
final readonly class GatewayPayment
{
    public function __construct(
        public string $providerPaymentId,
        public PaymentStatus $status,
        public int $amount,
        public string $currency,
    ) {}
}
