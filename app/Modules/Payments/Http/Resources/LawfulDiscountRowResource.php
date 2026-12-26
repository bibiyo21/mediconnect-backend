<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Appointments\DTOs\ClinicVisitRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of the lawful-discount list: the visit and the record. No patient data.
 *
 * @property array{visit: ClinicVisitRow, payment: \stdClass, clinic: array{id: string, name: string}, location: array{id: string, name: string}, doctor: array{id: string, display_name: string}} $resource
 */
final class LawfulDiscountRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $visit = $this->resource['visit'];

        return [
            'appointment_id' => $visit->appointmentId,
            'reference_code' => $visit->referenceCode,
            'clinic' => ['id' => (string) $this->resource['clinic']['id'], 'name' => (string) $this->resource['clinic']['name']],
            'location' => ['id' => (string) $this->resource['location']['id'], 'name' => (string) $this->resource['location']['name']],
            'starts_at' => $visit->startsAt->utc()->toIso8601ZuluString(),
            'timezone' => $visit->timezone,
            'discount' => new LawfulDiscountResource($this->resource['payment']),
        ];
    }
}
