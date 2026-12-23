<?php

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;

/** Bound wherever no real provider is configured (D-05 is open): nothing can be charged, confirmed or refunded. */
final class DisabledPaymentGateway implements PaymentGatewayInterface
{
    public function key(): string
    {
        return 'none';
    }

    public function assertAvailable(): void
    {
        throw new PaymentsUnavailable;
    }

    public function createPayment(PaymentOrder $order): GatewayCheckout
    {
        throw new PaymentsUnavailable;
    }

    public function verifyPayment(string $providerPaymentId): ?GatewayPayment
    {
        throw new PaymentsUnavailable;
    }

    public function cancelPayment(string $providerPaymentId): ?GatewayPayment
    {
        throw new PaymentsUnavailable;
    }

    public function getPaymentStatus(string $reference): ?GatewayPayment
    {
        throw new PaymentsUnavailable;
    }

    public function handleWebhook(string $rawBody, array $headers): GatewayEvent
    {
        throw new PaymentsUnavailable;
    }

    public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund
    {
        throw new PaymentsUnavailable;
    }

    public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund
    {
        throw new PaymentsUnavailable;
    }
}
