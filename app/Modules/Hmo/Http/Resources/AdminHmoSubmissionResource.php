<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** A submission in the review queue: the first text, how many patients sent it, and suggested organizations (never decided by the system). */
final class AdminHmoSubmissionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => $r->id,
            'submitted_name' => $r->submitted_name,
            'normalized_name' => $r->normalized_name,
            'status' => $r->status,
            'submitter_count' => (int) $r->submitter_count,
            'resolved_hmo' => $r->resolved_hmo_id === null ? null : ['id' => $r->resolved_hmo_id, 'name' => $r->resolved_name],
            'candidates' => $r->candidates,
            'reviewed_by' => $r->reviewed_by,
            'reviewed_at' => $r->reviewed_at === null ? null : Carbon::parse($r->reviewed_at)->toIso8601String(),
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ];
    }
}
