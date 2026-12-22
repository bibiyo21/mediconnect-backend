<?php

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Appointments\DTOs\ClinicVisitRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of the clinic-payment list: the visit, and its record unless the row is a visit still to follow up. No patient or HMO data.
 *
 * @property array{visit: ClinicVisitRow, payment: \stdClass|null, clinic: array{id: string, name: string}, location: array{id: string, name: string}, doctor: array{id: string, display_name: string}} $resource
 */
final class ClinicPaymentRowResource extends JsonResource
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
            'doctor' => ['id' => (string) $this->resource['doctor']['id'], 'display_name' => (string) $this->resource['doctor']['display_name']],
            'starts_at' => $visit->startsAt->utc()->toIso8601ZuluString(),
            'timezone' => $visit->timezone,
            /** The fee fixed at booking, in minor units. */
            'fee_amount' => (int) $visit->feeAmount,
            'currency' => $visit->currency,
            /** @var 'NOT_RECORDED'|'NO_CONSENT'|'NOT_COMPLETED'|null Only on `view=missing`. */
            'missing_group' => $visit->missingGroup,
            /** The record; null on `view=missing`. Its `commission_amount` is owed by the clinic, not received. */
            'payment' => $this->resource['payment'] === null ? null : new ClinicPaymentResource($this->resource['payment']),
        ];
    }
}
