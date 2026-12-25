<?php

namespace App\Modules\Hmo\Http\Resources;

use App\Modules\Hmo\Models\Hmo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An organization for `hmos.verify` administrators, any status. Never includes anything about members. */
final class AdminHmoResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Hmo $h */
        $h = $this->resource;

        return [
            'id' => $h->id,
            'canonical_name' => $h->canonical_name,
            'legal_name' => $h->legal_name,
            'slug' => $h->slug,
            'organization_type' => $h->organization_type,
            /** @var string|null */
            'ic_license_number' => $h->ic_license_number,
            'regulatory_status' => $h->regulatory_status,
            'verification_status' => $h->verification_status,
            /** @var string|null */
            'source_reference' => $h->source_reference,
            'source_date' => $h->source_date?->toDateString(),
            'verified_at' => $h->verified_at?->toIso8601String(),
            /** @var bool */
            'is_active' => $h->is_active,
            'status' => $h->status,
            /** @var string|null */
            'merged_into_hmo_id' => $h->merged_into_hmo_id,
            'created_at' => $h->created_at?->toIso8601String(),
            'updated_at' => $h->updated_at?->toIso8601String(),
        ];
    }
}
