<?php

namespace App\Modules\Payments\DTOs;

final readonly class GatewayCheckout
{
    /** @param 'REDIRECT'|'DEEP_LINK'|'NONE' $nextActionType */
    public function __construct(
        public string $providerPaymentId,
        public string $nextActionType,
        public ?string $nextActionUrl,
    ) {}
}
