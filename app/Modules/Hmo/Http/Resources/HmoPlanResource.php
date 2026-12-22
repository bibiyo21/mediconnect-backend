<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan and its sourced benefits. Listing a plan never promises coverage.
 *
 * @property \stdClass $resource
 */
final class HmoPlanResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $p = $this->resource;

        return [
            'id' => (string) $p->id,
            'hmo_id' => (string) $p->hmo_id,
            'name' => (string) $p->plan_name,
            'code' => $p->plan_code === null ? null : (string) $p->plan_code,
            'category' => $p->plan_category === null ? null : (string) $p->plan_category,
            'coverage_type' => $p->coverage_type === null ? null : (string) $p->coverage_type,
            'effective_from' => $p->effective_from === null ? null : (string) $p->effective_from,
            'effective_until' => $p->effective_until === null ? null : (string) $p->effective_until,
            'consultation_limit' => $p->consultation_limit === null ? null : (int) $p->consultation_limit,
            'copay_rule' => $p->copay_rule === null ? null : (string) $p->copay_rule,
            'loa_required' => $p->loa_required === null ? null : (bool) $p->loa_required,
            'eligibility_notes' => $p->eligibility_notes === null ? null : (string) $p->eligibility_notes,
            'verification_status' => (string) $p->verification_status,
            'benefits' => HmoPlanBenefitResource::collection($p->benefits),
        ];
    }
}
