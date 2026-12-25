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
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $planned = $this->resource['planned'] ?? null;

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
            /**
             * Sent only when a change is set to start later: its start and the settings it will bring. `settings` above are the ones in force
             * now (none set, and `effective_from` null, when there are none yet).
             *
             * @var array{from: string, settings: BookingSettingsResource}
             */
            'planned' => $this->when($planned !== null, fn () => [
                'from' => (string) ($planned['from'] ?? ''),
                'settings' => new BookingSettingsResource($planned['settings'] ?? []),
            ]),
        ];
    }
}
