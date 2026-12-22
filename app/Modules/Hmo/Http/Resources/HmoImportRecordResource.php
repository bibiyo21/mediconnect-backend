<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class HmoImportRecordResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;
        /** @var list<string> $errors */
        $errors = json_decode((string) ($r->validation_errors ?? '[]'), true);

        return [
            'id' => (string) $r->id,
            /** Null for a REMOVED row: the file has no line for it. */
            'row_number' => $r->row_number === null ? null : (int) $r->row_number,
            'diff_type' => (string) $r->diff_type,
            'proposed' => ['name' => (string) $r->parsed_name, 'legal_name' => (string) $r->parsed_legal_name, 'license_number' => $r->parsed_license_number === null ? null : (string) $r->parsed_license_number],
            /** What the directory holds now; null for a NEW row. */
            'current' => $r->matched_hmo_id === null ? null : [
                'id' => (string) $r->matched_hmo_id, 'name' => (string) $r->current_name, 'legal_name' => (string) $r->current_legal_name,
                'license_number' => $r->current_license_number === null ? null : (string) $r->current_license_number,
                'regulatory_status' => (string) $r->current_regulatory_status, 'verification_status' => (string) $r->current_verification_status,
                'status' => (string) $r->current_status,
                /** Send back as `organization_version` with the decision. */
                'version' => (string) $r->current_version,
            ],
            /** `matched_through_merge` is informational; any other code blocks approval. */
            'validation_errors' => $errors,
            'review_decision' => (string) $r->review_decision,
        ];
    }
}
