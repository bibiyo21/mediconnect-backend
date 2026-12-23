<?php

namespace App\Modules\Payments\DTOs;

use App\Modules\Payments\Enums\PaymentStatus;

/** The gateway's own answer about one payment: the only source of "paid". */
final readonly class GatewayPayment
{
    /** Upper case, without surrounding space: "php" from a provider is our "PHP". */
    public string $currency;

    public function __construct(
        public string $providerPaymentId,
        public PaymentStatus $status,
        public int $amount,
        string $currency,
    ) {
        $this->currency = strtoupper(trim($currency));
    }

    /** Whether the amount and currency can be written to the books at all. */
    public function hasUsableMoney(): bool
    {
        return $this->amount > 0 && preg_match('/^[A-Z]{3}$/', $this->currency) === 1;
    }
}
