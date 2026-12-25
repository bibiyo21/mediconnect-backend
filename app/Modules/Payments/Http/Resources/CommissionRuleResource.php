<?php

namespace App\Modules\Payments\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One platform commission rule. Rules are never edited: a change is a new rule, and the rule it replaces gets an end time.
 *
 * @property object{id: string, rate_basis_points: int|null, fixed_amount: int|null, currency: string, gateway_fee_bearer: string, effective_from: string, effective_until: string|null, reason: string|null, created_by: string|null, created_at: string} $resource
 */
final class CommissionRuleResource extends JsonResource
{
    /** @param  'ACTIVE'|'SCHEDULED'|'ENDED'  $status */
    public function __construct(object $resource, private readonly string $status)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $rule = $this->resource;
        $time = fn (?string $value): ?string => $value === null ? null : CarbonImmutable::parse($value)->utc()->toIso8601String();

        return [
            'id' => $rule->id,
            'scope_type' => 'PLATFORM',
            /** @var int|null The platform's share in basis points (100 = 1.00%). */
            'bps' => $rule->rate_basis_points === null ? null : (int) $rule->rate_basis_points,
            /** @var int|null A fixed part per payment in minor units; null for every rule made through the API. */
            'fixed_amount' => $rule->fixed_amount === null ? null : (int) $rule->fixed_amount,
            'currency' => $rule->currency,
            /** @var 'PLATFORM'|'DOCTOR'|'SHARED' Who carries the gateway fee. Informational: no fee is posted yet. */
            'gateway_fee_bearer' => $rule->gateway_fee_bearer,
            /** @var 'ACTIVE'|'SCHEDULED'|'ENDED' */
            'status' => $this->status,
            'effective_from' => $time($rule->effective_from),
            'effective_until' => $time($rule->effective_until),
            /** @var string|null */
            'reason' => $rule->reason,
            /** @var string|null */
            'created_by' => $rule->created_by,
            'created_at' => $time($rule->created_at),
        ];
    }
}
