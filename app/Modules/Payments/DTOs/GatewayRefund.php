<?php

namespace App\Modules\Payments\DTOs;

/** The gateway's own answer about one refund: the only source of "refunded". PENDING means accepted but not yet confirmed. */
final readonly class GatewayRefund
{
    /** @param 'PENDING'|'SUCCEEDED'|'FAILED' $status */
    public function __construct(
        public ?string $providerRefundId,
        public string $status,
    ) {}
}
