<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A refund as Finance sees it: identifiers, amounts, codes and times. No names, contacts, provider ids or clinical content.
 *
 * @property array{refund: Refund, payment: Payment, appointment_id: string, cancellation: CancellationFacts|null, refund_percent: int|null, can_decide: bool} $resource
 */
final class RefundResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $refund = $this->resource['refund'];
        $payment = $this->resource['payment'];
        $facts = $this->resource['cancellation'];
        $mismatch = $refund->getAttribute('reason_note') === Payment::AMOUNT_MISMATCH;

        return [
            'id' => $refund->id,
            'payment_id' => $refund->payment_id,
            'appointment_id' => $this->resource['appointment_id'],
            'amount' => ['amount' => (int) $refund->amount, 'currency' => (string) $refund->currency],
            /** The amount the payment captured, in minor units, so the approver can check a partial refund against it. For `AMOUNT_MISMATCH`: what was actually received (0 when the provider reported no usable amount). */
            'captured_amount' => $mismatch
                ? ['amount' => (int) $refund->amount, 'currency' => (string) $refund->currency]
                : ['amount' => (int) $payment->amount, 'currency' => (string) $payment->currency],
            /** What the payment asked the payer for. Differs from `captured_amount` only for `AMOUNT_MISMATCH`. */
            'expected_amount' => ['amount' => (int) $payment->amount, 'currency' => (string) $payment->currency],
            /** @var int|null The booking's doctor-cancel percentage the refund applies (a doctor cancellation only); null otherwise. */
            'refund_percent' => $this->resource['refund_percent'],
            /** @var 'PATIENT_CANCELLATION'|'DOCTOR_CANCELLATION'|'LATE_PAYMENT_SLOT_LOST'|'CAPTURE_ON_CANCELLED_BOOKING'|'PAYMENT_CANCELLED_BY_PAYER'|'SERVICE_ISSUE'|'ADMIN' */
            'reason_code' => $refund->reason_code,
            /** @var 'DUPLICATE_PAYMENT'|'AMOUNT_MISMATCH'|null Why a payment was set aside for Finance; null for every other refund. */
            'system_note' => $refund->getAttribute('reason_note'),
            /** @var 'REQUESTED'|'APPROVED'|'PROCESSING'|'SUCCEEDED'|'FAILED'|'REJECTED' */
            'status' => $refund->status,
            /** @var string|null The account that made the cancellation. */
            'requested_by' => $refund->requested_by,
            /** @var string */
            'requested_at' => $refund->created_at->utc()->toIso8601ZuluString(),
            /** @var string|null */
            'approved_by' => $refund->approved_by,
            /** @var string|null */
            'approved_at' => $refund->approved_at?->utc()->toIso8601ZuluString(),
            /** @var string|null */
            'rejected_by' => $refund->rejected_by,
            /** @var string|null */
            'rejected_at' => $refund->rejected_at?->utc()->toIso8601ZuluString(),
            /** @var string|null */
            'decision_note' => $refund->decision_note,
            /** @var string|null Set when the platform stopped by itself and a person must reconcile it. */
            'needs_review_at' => $refund->needs_review_at?->utc()->toIso8601ZuluString(),
            /** Codes and times of the cancelled booking; null when the booking is not cancelled. */
            'cancellation' => $facts === null ? null : [
                /** @var 'PATIENT'|'DOCTOR'|'CLINIC'|'SYSTEM'|null */
                'cancelled_by' => $facts->cancelledBy?->value,
                /** @var 'SCHEDULE_CONFLICT'|'NO_LONGER_NEEDED'|'BOOKED_BY_MISTAKE'|'DOCTOR_UNAVAILABLE'|'CLINIC_CLOSED'|'PATIENT_REQUEST'|'OTHER'|null */
                'reason' => $facts->reason?->value,
                /** @var string|null */
                'cancelled_at' => $facts->cancelledAt?->utc()->toIso8601ZuluString(),
                /** @var string */
                'starts_at' => $facts->startsAt->utc()->toIso8601ZuluString(),
                /** The clinic's time zone, to show the times in. */
                'timezone' => (string) $facts->timezone,
                /** @var 'FULL'|'PARTIAL'|'NONE'|null */
                'refund_eligibility' => $facts->eligibility?->value,
            ],
            /** Whether you may approve or reject it now. */
            'can_decide' => (bool) $this->resource['can_decide'],
        ];
    }
}
