<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment as its payer sees it. No provider ids and nothing about cards.
 *
 * @property array{payment: Payment, appointment_status: string, cancel_requested: bool, next_action: \stdClass|null, refund: Refund|null, can_start_payment: bool, due_at_clinic: int|null, expiry_reason: 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'|null} $resource
 */
final class PaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $payment = $this->resource['payment'];
        $next = $this->resource['next_action'];
        $refund = $this->resource['refund'];
        $dueAtClinic = $this->resource['due_at_clinic'];

        return [
            'id' => $payment->id,
            /** @var 'APPOINTMENT' */
            'payable_type' => $payment->payable_type,
            'payable_id' => $payment->payable_id,
            /** @var 'GCASH'|'MAYA'|'CARD_VISA'|'CARD_MASTERCARD' */
            'method' => $payment->method,
            'amount' => ['amount' => (int) $payment->amount, 'currency' => (string) $payment->currency],
            /**
             * Sent only when the booking has accepted terms that pay online: what is still to be collected at the clinic, in minor units;
             * `amount` is the online part alone. 0 where all of it is paid online, and once the visit will not take place (CANCELLED,
             * EXPIRED, NO_SHOW).
             *
             * @var array{amount: int, currency: string}
             */
            'due_at_clinic' => $this->when($dueAtClinic !== null, fn () => ['amount' => (int) $dueAtClinic, 'currency' => (string) $payment->currency]),
            /** @var 'INITIATED'|'PENDING'|'AUTHORIZED'|'PAID'|'FAILED'|'EXPIRED'|'CANCELLED'|'PARTIALLY_REFUNDED'|'REFUNDED' */
            'status' => $payment->status->value,
            /** @var 'PENDING_PAYMENT'|'PENDING_CONFIRMATION'|'CONFIRMED'|'CHECKED_IN'|'IN_PROGRESS'|'COMPLETED'|'CANCELLED'|'EXPIRED'|'NO_SHOW'|'INTERRUPTED' */
            'appointment_status' => $this->resource['appointment_status'],
            /**
             * Sent only when the booking expired because the clinic did not answer the request in time. The money is returned in full.
             *
             * @var 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'
             */
            'expiry_reason' => $this->when($this->resource['expiry_reason'] !== null, fn () => $this->resource['expiry_reason']),
            /** True while money of a different amount than this payment is with Finance: no new payment can be started. False once it was returned. */
            'under_review' => $payment->getAttribute('failure_code') === Payment::AMOUNT_MISMATCH && ! in_array($refund?->status, ['SUCCEEDED', 'CLOSED'], true),
            /** True when a new payment of this appointment can be started now: it waits for payment, its time is held, no payment is open and none is being checked. */
            'can_start_payment' => (bool) $this->resource['can_start_payment'],
            /** True while the payment is open but you asked to cancel it: no link is given. `POST /payments` with the same method goes on with it. */
            'cancel_requested' => (bool) $this->resource['cancel_requested'],
            /** @var string */
            'expires_at' => $payment->expires_at->utc()->toIso8601ZuluString(),
            /** @var string|null */
            'paid_at' => $payment->paid_at?->utc()->toIso8601ZuluString(),
            /** @var array{type: 'REDIRECT'|'DEEP_LINK'|'NONE', url: string|null}|null Where to send the payer while the payment is open; null while `cancel_requested`. Coming back from it proves nothing: poll the payment. */
            'next_action' => $next === null ? null : ['type' => (string) $next->next_action_type, 'url' => $next->next_action_url],
            /** @var array{status: 'REQUESTED'|'APPROVED'|'PROCESSING'|'SUCCEEDED'|'FAILED'|'REJECTED'|'CLOSED', reason_code: string, amount: array{amount: int, currency: string}}|null */
            'refund' => $refund === null ? null : ['status' => $refund->status, 'reason_code' => $refund->reason_code, 'amount' => ['amount' => $refund->amount, 'currency' => $refund->currency]],
        ];
    }
}
