<?php

namespace App\Modules\Accreditation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An accreditation with its documents (never a storage path) and, on the reviewer's detail view, its history.
 *
 * @property \stdClass $resource
 */
final class AccreditationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => (string) $r->id,
            'clinic_id' => (string) $r->clinic_id,
            'clinic_name' => (string) $r->clinic_name,
            'location_name' => (string) $r->location_name,
            ...(new AccreditedHmoResource($r))->toArray($request),
            'accreditation_reference' => $r->accreditation_reference === null ? null : (string) $r->accreditation_reference,
            'effective_from' => (string) $r->effective_from,
            'effective_until' => $r->effective_until === null ? null : (string) $r->effective_until,
            'verification_status' => (string) $r->verification_status,
            /** Why it was rejected, as the reviewer wrote it; null unless REJECTED. */
            'rejection_reason' => $r->rejection_reason === null ? null : (string) $r->rejection_reason,
            'documents' => AccreditationDocumentResource::collection($r->documents),
            'history' => AccreditationEventResource::collection($this->when(isset($r->history), fn () => $r->history)),
        ];
    }
}
