<?php

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Exceptions\InvalidWebhookSignature;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;

/**
 * A payment provider adapter (CLAUDE.md §14.2). Card data never passes through this application: adapters redirect to the provider's
 * own page. Every call may throw PaymentsUnavailable; createPayment and refundPayment must be idempotent on the reference given.
 */
interface PaymentGatewayInterface
{
    /** The adapter key stored on payments and used in the webhook URL. */
    public function key(): string;

    /** @throws PaymentsUnavailable when no payments can be taken at all */
    public function assertAvailable(): void;

    public function createPayment(PaymentOrder $order): GatewayCheckout;

    /** Must report money that was taken as PAID even when the checkout page has since expired or been cancelled: otherwise it is lost. */
    public function verifyPayment(string $providerPaymentId): ?GatewayPayment;

    /**
     * Asks the provider to close an unpaid payment, then returns what the provider says about it now: CANCELLED or EXPIRED only when it
     * can no longer be paid, PAID when money was already taken, otherwise unchanged (refused). Null when the provider does not know it.
     * Safe to repeat.
     */
    public function cancelPayment(string $providerPaymentId): ?GatewayPayment;

    /** Lookup by our reference, for a payment whose creation answer we never received. */
    public function getPaymentStatus(string $reference): ?GatewayPayment;

    /**
     * Checks the signature over the raw body, then reads the event.
     *
     * @param  array<string, string>  $headers  lower-case header names
     *
     * @throws InvalidWebhookSignature
     */
    public function handleWebhook(string $rawBody, array $headers): GatewayEvent;

    /**
     * Submits a refund. PENDING until the provider confirms the money left; FAILED when it refuses.
     *
     * FAILED must be final: this submission can never send money afterwards, because Finance may then send it again or pay it by
     * hand. Anything uncertain (a timeout, an unknown or reversible state) is PENDING. Confirm this with the provider before
     * connecting it: it is the only real prevention of a double return, the checks here only find one.
     */
    public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund;

    /** What became of a refund, by our reference; null when the provider never received it. Asked before ever submitting again. */
    public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund;
}
