<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

final class HmoDuplicateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => $r->id,
            'source' => ['id' => $r->source_hmo_id, 'name' => $r->source_name, 'verification_status' => $r->source_verification, 'merged' => $r->source_status === 'MERGED'],
            'candidate' => ['id' => $r->candidate_hmo_id, 'name' => $r->candidate_name, 'verification_status' => $r->candidate_verification, 'merged' => $r->candidate_status === 'MERGED'],
            'similarity_score' => (float) $r->similarity_score,
            'match_reason' => $r->match_reason,
            'relationship_type' => $r->relationship_type,
            'review_status' => $r->review_status,
            'reviewed_at' => $r->reviewed_at === null ? null : Carbon::parse($r->reviewed_at)->toIso8601String(),
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ];
    }
}
