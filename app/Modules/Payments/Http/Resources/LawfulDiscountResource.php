<?php

namespace App\Modules\Payments\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A lawful discount recorded by a clinic. Money in minor units. No ID number, name or health detail.
 *
 * @property \stdClass $resource
 */
final class LawfulDiscountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;
        $at = fn (?string $time) => $time === null ? null : CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return [
            'id' => (string) $r->id,
            'appointment_id' => (string) $r->appointment_id,
            /** @var 'SENIOR_CITIZEN'|'PWD' */
            'kind' => (string) $r->kind,
            'amount' => (int) $r->amount,
            'currency' => (string) $r->currency,
            'recorded_at' => (string) $at($r->recorded_at),
            'voided_at' => $at($r->voided_at),
            /** @var 'WRONG_AMOUNT'|'WRONG_VISIT'|'OTHER'|null */
            'void_reason' => $r->void_reason,
        ];
    }
}
