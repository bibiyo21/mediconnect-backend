<?php

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\InvalidWebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * A pretend provider for local development and tests only: no money moves. Its "server side" lives in the cache; settle() plays the
 * part of the payer approving or declining. Refuses to exist in any other environment.
 */
final class FakePaymentGateway implements PaymentGatewayInterface
{
    public const SIGNATURE_HEADER = 'x-fake-signature';

    private const DAYS = 7;

    public function __construct(private readonly string $secret, private readonly int $toleranceSeconds)
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('The fake payment gateway is for local and testing environments only.');
        }
    }

    public function key(): string
    {
        return 'fake';
    }

    public function assertAvailable(): void {}

    public function createPayment(PaymentOrder $order): GatewayCheckout
    {
        $id = 'fake_pay_'.str_replace('-', '', $order->reference);
        // Idempotent on the reference: a retried creation returns the same payment and never resets its status.
        Cache::add($this->cacheKey($id), [
            'status' => PaymentStatus::Pending->value, 'amount' => $order->amount, 'currency' => $order->currency,
            'expires_at' => $order->expiresAt->getTimestamp(), 'refunds' => [], 'return_url' => $order->returnUrl,
        ], now()->addDays(self::DAYS));

        return new GatewayCheckout($id, 'REDIRECT', 'https://fake-gateway.invalid/checkout/'.$id);
    }

    public function verifyPayment(string $providerPaymentId): ?GatewayPayment
    {
        $state = $this->state($providerPaymentId);
        if ($state === null) {
            return null;
        }
        $status = PaymentStatus::from($state['status']);
        if ($status === PaymentStatus::Pending && $state['expires_at'] <= CarbonImmutable::now()->getTimestamp()) {
            $status = PaymentStatus::Expired;
        }

        return new GatewayPayment($providerPaymentId, $status, $state['amount'], $state['currency']);
    }

    public function cancelPayment(string $providerPaymentId): ?GatewayPayment
    {
        $answer = $this->verifyPayment($providerPaymentId);
        // Only an unpaid, untouched payment can be closed: one the payer already approved (AUTHORIZED) is refused.
        if ($answer === null || $answer->status !== PaymentStatus::Pending) {
            return $answer;
        }
        $this->settle($providerPaymentId, PaymentStatus::Cancelled);

        return $this->verifyPayment($providerPaymentId);
    }

    public function getPaymentStatus(string $reference): ?GatewayPayment
    {
        return $this->verifyPayment('fake_pay_'.str_replace('-', '', $reference));
    }

    public function handleWebhook(string $rawBody, array $headers): GatewayEvent
    {
        if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $headers[self::SIGNATURE_HEADER] ?? '', $m) !== 1
            || abs(CarbonImmutable::now()->getTimestamp() - (int) $m[1]) > $this->toleranceSeconds
            || ! hash_equals($this->sign((int) $m[1], $rawBody), $m[2])) {
            throw new InvalidWebhookSignature('Invalid signature.');
        }
        $body = json_decode($rawBody, true);
        $id = is_array($body) ? ($body['id'] ?? null) : null;
        if (! is_array($body) || ! is_string($id) || $id === '') {
            throw new InvalidWebhookSignature('Unreadable event.');
        }
        $text = fn (mixed $v): ?string => is_string($v) && $v !== '' ? mb_substr($v, 0, 100) : null;

        return new GatewayEvent(mb_substr($id, 0, 100), mb_substr((string) $text($body['type'] ?? null), 0, 60),
            $text($body['data']['payment_id'] ?? null), $text($body['data']['reference'] ?? null));
    }

    public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund
    {
        $state = $this->state($providerPaymentId);
        if ($state === null || $state['status'] !== PaymentStatus::Paid->value || $amount > $state['amount'] || $currency !== $state['currency']) {
            return new GatewayRefund(null, 'FAILED');
        }
        $state['refunds'][$refundReference] ??= $amount;
        $this->put($providerPaymentId, $state);

        return $this->refundAnswer($state, $refundReference);
    }

    public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund
    {
        $state = $this->state($providerPaymentId);

        return isset($state['refunds'][$refundReference]) ? $this->refundAnswer($state, $refundReference) : null;
    }

    /* Test and local controls: what the payer and the provider would do. */

    public function settle(string $providerPaymentId, PaymentStatus $status, ?int $amount = null, ?string $currency = null): void
    {
        $state = $this->state($providerPaymentId) ?? throw new LogicException('Unknown fake payment.');
        $state['status'] = $status->value;
        $state['amount'] = $amount ?? $state['amount'];
        $state['currency'] = $currency ?? $state['currency'];
        $this->put($providerPaymentId, $state);
    }

    /** @param 'PENDING'|'SUCCEEDED'|'FAILED' $status what the provider says about this payment's refunds from now on */
    public function settleRefunds(string $providerPaymentId, string $status): void
    {
        $state = $this->state($providerPaymentId) ?? throw new LogicException('Unknown fake payment.');
        $state['refund_status'] = $status;
        $this->put($providerPaymentId, $state);
    }

    /** @param 'PENDING'|'SUCCEEDED'|'FAILED' $status what the provider says about this one submission from now on */
    public function settleRefund(string $providerPaymentId, string $refundReference, string $status): void
    {
        $state = $this->state($providerPaymentId) ?? throw new LogicException('Unknown fake payment.');
        $state['refund_statuses'][$refundReference] = $status;
        $this->put($providerPaymentId, $state);
    }

    public function returnUrlOf(string $providerPaymentId): ?string
    {
        return $this->state($providerPaymentId)['return_url'] ?? null;
    }

    /** @return list<int> amounts asked back, one per distinct refund reference */
    public function refundsOf(string $providerPaymentId): array
    {
        return array_values($this->state($providerPaymentId)['refunds'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $extra  other data a real provider would send along
     * @return array{0: string, 1: string} a signed webhook: raw body and signature header value
     */
    public function webhook(string $providerPaymentId, string $type, string $eventId, array $extra = []): array
    {
        $body = (string) json_encode(['id' => $eventId, 'type' => $type, 'data' => ['payment_id' => $providerPaymentId, ...$extra]]);
        $time = CarbonImmutable::now()->getTimestamp();

        return [$body, "t={$time},v1=".$this->sign($time, $body)];
    }

    /** @param array<string, mixed> $state */
    private function refundAnswer(array $state, string $refundReference): GatewayRefund
    {
        return new GatewayRefund('fake_ref_'.str_replace('-', '', $refundReference), $state['refund_statuses'][$refundReference] ?? $state['refund_status'] ?? 'SUCCEEDED');
    }

    private function sign(int $time, string $body): string
    {
        return hash_hmac('sha256', $time.'.'.$body, $this->secret);
    }

    /** @return array{status: string, amount: int, currency: string, expires_at: int, refunds: array<string, int>, return_url?: string|null, refund_status?: 'PENDING'|'SUCCEEDED'|'FAILED', refund_statuses?: array<string, 'PENDING'|'SUCCEEDED'|'FAILED'>}|null */
    private function state(string $providerPaymentId): ?array
    {
        return Cache::get($this->cacheKey($providerPaymentId));
    }

    /** @param array<string, mixed> $state */
    private function put(string $providerPaymentId, array $state): void
    {
        Cache::put($this->cacheKey($providerPaymentId), $state, now()->addDays(self::DAYS));
    }

    private function cacheKey(string $providerPaymentId): string
    {
        return 'fake-gateway:'.$providerPaymentId;
    }
}
