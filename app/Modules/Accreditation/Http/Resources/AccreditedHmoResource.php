<?php

namespace App\Modules\Accreditation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A verified, current accreditation of one location.
 *
 * @property \stdClass $resource
 */
final class AccreditedHmoResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'hmo' => ['id' => (string) $this->resource->hmo_id, 'name' => (string) $this->resource->hmo_name],
            'clinic_location_id' => (string) $this->resource->clinic_location_id,
        ];
    }
}
