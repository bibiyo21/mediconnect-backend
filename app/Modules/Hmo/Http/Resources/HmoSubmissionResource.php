<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A patient's own submission: their own text and where it stands. The administrators' note and other submitters are never shown. A pending
 * submission is never an accredited organization; `resolved_hmo` appears only once an administrator has decided.
 */
final class HmoSubmissionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            'id' => $r->id,
            'name' => $r->original_input,
            'status' => $r->status,
            'resolved_hmo' => $r->resolved_hmo_id === null ? null : ['id' => $r->resolved_hmo_id, 'name' => $r->resolved_name],
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
        ];
    }
}
