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
 *
 * What a provider must guarantee about refunds (docs/decisions/refund-state-model.md section 4). Get it in writing before connecting one:
 *  C1. FAILED is final. Otherwise money may go back twice; the checks here only find that.
 *  C2. "Never received" (refundStatus null) is definite: no time limit on the lookup, and a refund just accepted is visible at once. An
 *      adapter that cannot be sure must throw. Otherwise a refund that was never received may not be submitted again.
 *  C3. The same reference never pays twice, for as long as the payment can be refunded and not only for a day.
 *  C4. SUCCEEDED is final; a refund that bounces is reported as something new. Otherwise the patient is owed money shown as refunded.
 *  C5. An acknowledged reference stays known. Otherwise the refund waits, flagged; it is never sent again.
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
     * FAILED must be final (C1): this submission can never send money afterwards, because Finance may then send it again or pay it by
     * hand. Anything uncertain (a timeout, an unknown or reversible state) is PENDING.
     */
    public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund;

    /** What became of a refund, by our reference; null only when the provider definitely never received it (C2). Asked before ever submitting again. */
    public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund;
}
