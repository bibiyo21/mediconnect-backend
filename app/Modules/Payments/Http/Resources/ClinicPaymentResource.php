<?php

namespace App\Modules\Payments\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment taken at the clinic. Money in minor units. No patient or HMO data.
 *
 * @property \stdClass $resource
 */
final class ClinicPaymentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;
        $at = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return [
            'id' => (string) $r->id,
            'appointment_id' => (string) $r->appointment_id,
            /**
             * Sent for a self-pay record only; a record without it is of an HMO visit.
             *
             * @var 'SELF_PAY'
             */
            'kind' => $this->when($r->kind === 'SELF_PAY', 'SELF_PAY'),
            /** @var 'CASH'|'CARD'|'BANK_TRANSFER'|'OTHER' How it was paid, where the clinic said so (always for a self-pay record). */
            'method' => $this->when($r->method !== null, $r->method),
            /** @var string The clinic's own slip or transaction number, where it gave one. */
            'reference' => $this->when($r->reference !== null, $r->reference),
            /** For SELF_PAY, all that the visit leaves to pay at the clinic, not what was left before this record. */
            'amount_due' => (int) $r->amount_due,
            'amount_collected' => (int) $r->amount_collected,
            'currency' => (string) $r->currency,
            /** @var 'LEGAL_DISCOUNT'|'CLINIC_DISCOUNT'|'PARTIAL_PAYMENT'|'NOT_COLLECTED'|null */
            'shortfall_reason' => $r->shortfall_reason,
            /** Only for callers with `payments.view` on this clinic location. */
            'commission_amount' => $this->when((bool) $r->shows_commission, fn () => (int) $r->commission_amount),
            'recorded_at' => (string) $at($r->recorded_at),
            'voided_at' => $at($r->voided_at),
            /** @var 'WRONG_AMOUNT'|'WRONG_VISIT'|'CLINIC_REFUNDED'|'OTHER'|null */
            'void_reason' => $r->void_reason,
        ];
    }
}
