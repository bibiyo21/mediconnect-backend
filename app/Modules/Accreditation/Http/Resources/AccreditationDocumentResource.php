<?php

namespace App\Modules\Accreditation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A document by id; never its storage path.
 *
 * @property \stdClass $resource
 */
final class AccreditationDocumentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => (string) $r->id,
            'document_type' => (string) $r->document_type,
            'scan_status' => (string) $r->scan_status,
            'approved' => $r->approved_at !== null,
        ];
    }
}
