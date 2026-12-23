<?php

namespace Tests\Support;

use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;
use App\Modules\Payments\Gateways\FakePaymentGateway;

/**
 * A provider whose refunds behave like real ones: a submission is only something other than "never received" after our code submitted it.
 * Payments go to the fake gateway. The refund states are plain properties, so a test can put them back and see what was submitted.
 */
class ScriptedRefundProvider implements PaymentGatewayInterface
{
    /** @var array<string, string> by reference: PENDING, SUCCEEDED, FAILED; NONE or LOST for "never received" */
    public array $held = [];

    /** @var list<string> the references that arrived since this was last emptied */
    public array $submitted = [];

    /** What a submission becomes when it arrives. */
    public string $takes = 'SUCCEEDED';

    /** up; down: cannot be reached; dropped: a submission does not arrive; lost: it arrives and the answer does not; changed: another provider */
    public string $link = 'up';

    public function __construct(private readonly FakePaymentGateway $payments) {}

    public function key(): string
    {
        return $this->link === 'changed' ? 'another' : 'fake';
    }

    public function assertAvailable(): void {}

    public function createPayment(PaymentOrder $order): GatewayCheckout
    {
        return $this->payments->createPayment($order);
    }

    public function verifyPayment(string $providerPaymentId): ?GatewayPayment
    {
        return $this->payments->verifyPayment($providerPaymentId);
    }

    public function cancelPayment(string $providerPaymentId): ?GatewayPayment
    {
        return $this->payments->cancelPayment($providerPaymentId);
    }

    public function getPaymentStatus(string $reference): ?GatewayPayment
    {
        return $this->payments->getPaymentStatus($reference);
    }

    public function handleWebhook(string $rawBody, array $headers): GatewayEvent
    {
        return $this->payments->handleWebhook($rawBody, $headers);
    }

    public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund
    {
        if (in_array($this->link, ['down', 'dropped'], true)) {
            throw new PaymentsUnavailable;
        }
        if ($this->answer($refundReference) === null) {
            $this->held[$refundReference] = $this->takes;
            $this->submitted[] = $refundReference;
        }
        if ($this->link === 'lost') {
            throw new PaymentsUnavailable;
        }

        return $this->answer($refundReference) ?? throw new PaymentsUnavailable;
    }

    public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund
    {
        return $this->link === 'down' ? throw new PaymentsUnavailable : $this->answer($refundReference);
    }

    private function answer(string $reference): ?GatewayRefund
    {
        $state = $this->held[$reference] ?? 'NONE';

        return in_array($state, ['PENDING', 'SUCCEEDED', 'FAILED'], true) ? new GatewayRefund("scripted-{$reference}", $state) : null;
    }
}
