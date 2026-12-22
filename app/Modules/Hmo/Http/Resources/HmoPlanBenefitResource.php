<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A benefit from a stated source. limit_amount is centavos of currency.
 *
 * @property \stdClass $resource
 */
final class HmoPlanBenefitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => (string) $r->id,
            'benefit_type' => (string) $r->benefit_type,
            'description' => (string) $r->description,
            'limit_amount' => $r->limit_amount === null ? null : (int) $r->limit_amount,
            'currency' => $r->currency === null ? null : (string) $r->currency,
            'limit_count' => $r->limit_count === null ? null : (int) $r->limit_count,
        ];
    }
}
