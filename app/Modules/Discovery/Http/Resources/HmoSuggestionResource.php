<?php

namespace App\Modules\Discovery\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A verified organization suggested while typing (D-29).
 *
 * @property array<string, mixed> $resource
 */
final class HmoSuggestionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $r = $this->resource;

        return [
            /** @var string */
            'id' => $r['id'],
            /** @var string */
            'name' => $r['name'],
            /** @var string */
            'organization_type' => $r['organization_type'],
        ];
    }
}
