<?php

namespace App\Modules\Scheduling\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One version of a location's or service mode's booking settings: who changed which setting, and when.
 *
 * @property array<string, mixed> $resource
 */
final class BookingPolicyVersionResource extends JsonResource
{
    /** @return array{scope_type: string, scope_id: string, clinic_location_id: string, version: int, effective_from: string, effective_until: string|null, changed_by: string|null, changed: list<string>, settings: BookingSettingsResource} */
    public function toArray(Request $request): array
    {
        return [
            'scope_type' => (string) $this->resource['scope_type'],
            'scope_id' => (string) $this->resource['scope_id'],
            'clinic_location_id' => (string) $this->resource['clinic_location_id'],
            'version' => (int) $this->resource['version'],
            'effective_from' => (string) $this->resource['effective_from'],
            'effective_until' => $this->resource['effective_until'] === null ? null : (string) $this->resource['effective_until'],
            /** The user who saved it; null for a row the platform set up. */
            'changed_by' => $this->resource['changed_by'] === null ? null : (string) $this->resource['changed_by'],
            /**
             * The settings that differ from the version before.
             *
             * @var list<string>
             */
            'changed' => $this->resource['changed'],
            'settings' => new BookingSettingsResource($this->resource['settings']),
        ];
    }
}
