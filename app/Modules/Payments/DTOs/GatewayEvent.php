<?php

namespace App\Modules\Payments\DTOs;

/** A webhook whose signature was verified. It only says "look again": status and amount are re-read from the gateway. */
final readonly class GatewayEvent
{
    public function __construct(
        public string $eventId,
        public string $type,
        public ?string $providerPaymentId,
        public ?string $reference,
    ) {}
}
