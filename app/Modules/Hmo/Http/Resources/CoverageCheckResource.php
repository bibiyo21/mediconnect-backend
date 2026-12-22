<?php

namespace App\Modules\Hmo\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A coverage check as the clinic that answers it sees it. The card number is masked; the LOA reference and notes are never returned.
 *
 * @property \stdClass $resource
 */
final class CoverageCheckResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;
        $at = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return [
            'id' => (string) $r->id,
            /** @var 'NOT_CHECKED'|'PENDING'|'VERIFIED'|'REJECTED'|'EXPIRED'|'UNAVAILABLE' */
            'status' => $r->status,
            'appointment' => $r->appointment_id === null ? null : ['id' => (string) $r->appointment_id, 'reference_code' => (string) $r->reference_code, 'starts_at' => (string) $at($r->starts_at)],
            'walk_in' => $r->walkin_queue_entry_id === null ? null : ['entry_id' => (string) $r->walkin_queue_entry_id, 'queue_number' => (int) $r->queue_number],
            'patient' => ['first_name' => (string) $r->first_name, 'last_name' => (string) $r->last_name],
            'hmo_name' => (string) $r->hmo_name,
            'plan_name' => $r->plan_name === null ? null : (string) $r->plan_name,
            'membership_number_masked' => $r->membership_number_last4 === null ? null : '••••'.$r->membership_number_last4,
            'loa_required' => $r->loa_required === null ? null : (bool) $r->loa_required,
            'checked_at' => $at($r->checked_at),
            /**
             * Why coverage cannot be confirmed for this visit as it stands. Show it before staff call the HMO. Null when nothing blocks it.
             *
             * @var array{code: string, message: string}|null
             */
            'blocking_reason' => $r->blocking_reason,
            /** The patient agreed to pay the fee themselves. */
            'self_pay_consented' => $r->self_pay_fallback_consent_id !== null,
            'created_at' => (string) $at($r->created_at),
        ];
    }
}
