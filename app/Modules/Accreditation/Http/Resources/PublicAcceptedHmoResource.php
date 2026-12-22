<?php

namespace App\Modules\Accreditation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A verified, current acceptance. It does not promise coverage (§12.10).
 *
 * @property \stdClass $resource
 */
final class PublicAcceptedHmoResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'hmo' => ['id' => (string) $r->hmo_id, 'name' => (string) $r->hmo_name, 'regulator_not_listed' => $r->regulatory_status === 'NOT_LISTED'],
            'plan' => $r->hmo_plan_id === null ? null : ['id' => (string) $r->hmo_plan_id, 'name' => (string) $r->plan_name],
            'clinic_location_id' => $r->clinic_location_id === null ? null : (string) $r->clinic_location_id,
            'consultation_type' => (string) $r->consultation_type,
            'loa_required' => $r->loa_required === null ? null : (bool) $r->loa_required,
        ];
    }
}
