<?php

namespace App\Modules\Accreditation\Http\Resources;

use App\Modules\Accreditation\Services\ReviewRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An acceptance with its status, for the doctor, the clinic and reviewers.
 *
 * @property \stdClass $resource
 */
final class AcceptanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => (string) $r->id,
            'doctor_id' => (string) $r->doctor_profile_id,
            'doctor_name' => (string) $r->doctor_name,
            /** Null, with `location_name`, when the row has no location. */
            'clinic_name' => $r->clinic_name === null ? null : (string) $r->clinic_name,
            'location_name' => $r->location_name === null ? null : (string) $r->location_name,
            ...(new PublicAcceptedHmoResource($r))->toArray($request),
            'effective_from' => (string) $r->effective_from,
            'effective_until' => $r->effective_until === null ? null : (string) $r->effective_until,
            'expired' => $r->effective_until !== null && $r->effective_until < ReviewRules::today(),
            'verification_status' => (string) $r->verification_status,
            'review_note' => $r->review_note === null ? null : (string) $r->review_note,
        ];
    }
}
