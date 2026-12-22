<?php

namespace App\Modules\Hmo\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

final class HmoImportBatchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $b = $this->resource;
        /** @var array{new: int, changed: int, unchanged: int, removed: int, invalid: int} $counts */
        $counts = json_decode((string) $b->counts, true);

        return [
            'id' => (string) $b->id,
            'source' => ['name' => (string) $b->source_name, 'type' => (string) $b->source_type, 'url' => $b->source_url === null ? null : (string) $b->source_url],
            'publication_date' => (string) $b->source_publication_date,
            'sha256' => (string) $b->raw_file_sha256,
            'status' => (string) $b->status,
            'counts' => $counts,
            'retrieved_at' => Carbon::parse($b->retrieved_at)->toIso8601String(),
            'applied_at' => $b->applied_at === null ? null : Carbon::parse($b->applied_at)->toIso8601String(),
        ];
    }
}
