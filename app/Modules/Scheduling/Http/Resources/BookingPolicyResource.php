<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Services\BookingPolicies;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The booking settings of one location or service mode. A setting that is null is not set there and inherits.
 *
 * @phpstan-import-type Current from BookingPolicies
 *
 * @property Current $resource
 */
final class BookingPolicyResource extends JsonResource
{
    /** @return array{scope_type: string, scope_id: string, clinic_location_id: string, version: int, effective_from: string|null, settings: BookingSettingsResource} */
    public function toArray(Request $request): array
    {
        return [
            /** CLINIC_LOCATION or SERVICE_MODE. */
            'scope_type' => (string) $this->resource['scope_type'],
            'scope_id' => $this->resource['scope_id'],
            'clinic_location_id' => $this->resource['clinic_location_id'],
            /** Send it back as `expected_version`. 0 = never set. */
            'version' => (int) $this->resource['version'],
            /** Null when never set. */
            'effective_from' => $this->resource['effective_from'] === null ? null : (string) $this->resource['effective_from'],
            'settings' => new BookingSettingsResource($this->resource['settings']),
        ];
    }
}
