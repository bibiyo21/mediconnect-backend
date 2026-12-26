<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A refund as Finance sees it: identifiers, amounts, codes and times. No names, contacts, provider ids or clinical content.
 *
 * @property array{refund: Refund, payment: Payment, appointment_id: string, cancellation: CancellationFacts|null, fee_waiver: array{source: string, reason_code: string, amount_waived: int}|null, refund_percent: int|null, can_decide: bool, actions: list<\stdClass>, available_actions: list<string>, user_id: string, conflicted: bool} $resource
 */
final class RefundResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $refund = $this->resource['refund'];
        $payment = $this->resource['payment'];
        $facts = $this->resource['cancellation'];
        $waiver = $this->resource['fee_waiver'];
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
            /** @var 'PATIENT_CANCELLATION'|'DOCTOR_CANCELLATION'|'PATIENT_NO_SHOW'|'LATE_PAYMENT_SLOT_LOST'|'CAPTURE_ON_CANCELLED_BOOKING'|'PAYMENT_CANCELLED_BY_PAYER'|'BOOKING_NOT_APPROVED'|'SERVICE_ISSUE'|'ADMIN' */
            'reason_code' => $refund->reason_code,
            /** @var 'DUPLICATE_PAYMENT'|'AMOUNT_MISMATCH'|null Why a payment was set aside for Finance; null for every other refund. */
            'system_note' => $refund->getAttribute('reason_note'),
            /** @var 'REQUESTED'|'APPROVED'|'PROCESSING'|'SUCCEEDED'|'FAILED'|'REJECTED'|'CLOSED' */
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
            /** @var 'RETURNED_TWICE'|'UNCONFIRMED'|'REFUSED'|'PROVIDER_NOT_CONFIGURED'|'DOCTOR_ALREADY_PAID'|'DOCTOR_PAYABLE_NEGATIVE'|'REJECTION_RECORDED'|'REPORTED_AFTER_HANDLED'|'REPORTED_AFTER_CLOSE'|null Why `needs_review_at` is set. */
            'review_reason' => $refund->review_reason,
            /** @var array{amount: int, currency: string}|null What the provider reported for an entry whose amount cannot be booked (`amount` 0). Such an entry cannot be closed. */
            'provider_reported' => $refund->reported_amount === null ? null : ['amount' => $refund->reported_amount, 'currency' => (string) $refund->reported_currency],
            /** @var string|null Set when Finance handled a second return, or an amount that cannot be booked, outside the system. */
            'handled_outside_at' => $refund->handled_outside_at?->utc()->toIso8601ZuluString(),
            /** @var array{amount: int, currency: string}|null What the books do not show against the provider's statement: the returns after the first, or the amount named for an entry that was not booked (once handled, the amount that was handled). A return counts once it is sent. */
            'outside_books' => $refund->outsideBooks(),
            /** @var int How many submissions the provider still has on their way. Above 0, wait: do not settle anything outside the system yet. */
            'returns_on_their_way' => $refund->returnsOnTheirWay(),
            /** @var array{source: 'POLICY'|'STAFF', reason_code: 'FOLLOW_UP'|'FOLLOW_UP_VISIT'|'ONLINE_PAYMENT_NOT_POSSIBLE'|'CLINIC_ERROR'|'GOODWILL'|'OTHER', amount_waived: array{amount: int, currency: string}}|null The reservation fee waived on this booking: by the clinic's follow-up rule or by a clinic manager; null when none was. */
            'fee_waiver' => $waiver === null ? null : ['source' => $waiver['source'], 'reason_code' => $waiver['reason_code'],
                'amount_waived' => ['amount' => $waiver['amount_waived'], 'currency' => (string) $payment->currency]],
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
            /** @var string|null Set when the money went back another way than through the payment provider. */
            'returned_manually_at' => $refund->returned_manually_at?->utc()->toIso8601ZuluString(),
            /** @var list<'CLOSE'|'RESEND'|'MANUAL_RETURN'|'HANDLED_OUTSIDE'> Two-person actions you may ask for now. */
            'available_actions' => $this->resource['available_actions'],
            /**
             * Two-person actions asked for so far, oldest first.
             *
             * @var list<array{id: string, action: 'CLOSE'|'RESEND'|'MANUAL_RETURN'|'HANDLED_OUTSIDE', status: 'PENDING'|'APPROVED'|'REJECTED', reason: string, method: string|null, reference: string|null, returned_on: string|null, proof_scan_status: string|null, provider_reported: array{amount: int, currency: string}|null, requested_by: string, requested_at: string, decided_by: string|null, decided_at: string|null, decision_note: string|null, can_approve: bool, can_reject: bool}>
             */
            'actions' => array_map(fn (\stdClass $action) => $this->action($action), $this->resource['actions']),
        ];
    }

    /** @return array{id: string, action: 'CLOSE'|'RESEND'|'MANUAL_RETURN'|'HANDLED_OUTSIDE', status: 'PENDING'|'APPROVED'|'REJECTED', reason: string, method: string|null, reference: string|null, returned_on: string|null, proof_scan_status: string|null, provider_reported: array{amount: int, currency: string}|null, requested_by: string, requested_at: string, decided_by: string|null, decided_at: string|null, decision_note: string|null, can_approve: bool, can_reject: bool} */
    private function action(\stdClass $row): array
    {
        $time = fn (?string $at): ?string => $at === null ? null : CarbonImmutable::parse($at)->utc()->toIso8601ZuluString();

        return [
            'id' => $row->id,
            'action' => $row->action,
            'status' => $row->status,
            'reason' => $row->reason,
            'method' => $row->method,
            'reference' => $row->reference,
            'returned_on' => $row->returned_on,
            'proof_scan_status' => $row->proof_scan_status,
            // What the provider had named when a `HANDLED_OUTSIDE` request was made.
            'provider_reported' => $row->reported_amount === null ? null : ['amount' => (int) $row->reported_amount, 'currency' => (string) $row->reported_currency],
            'requested_by' => $row->requested_by,
            'requested_at' => (string) $time($row->created_at),
            'decided_by' => $row->decided_by,
            'decided_at' => $time($row->decided_at),
            'decision_note' => $row->decision_note,
            'can_approve' => $row->status === 'PENDING' && $row->requested_by !== $this->resource['user_id'] && ! $this->resource['conflicted']
                && ($row->action !== 'MANUAL_RETURN' || $row->proof_scan_status === 'CLEAN'),
            // Turning down (or taking back your own) is open to anyone without a part in the money.
            'can_reject' => $row->status === 'PENDING' && ! $this->resource['conflicted'],
        ];
    }
}
