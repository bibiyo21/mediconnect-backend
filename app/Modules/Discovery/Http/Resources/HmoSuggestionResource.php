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
            /**
             * True when the regulator's register does not list this organization: show a warning. It cannot be used for a new visit (`hmo_not_on_register`).
             *
             * @var bool
             */
            'regulator_not_listed' => (bool) $r['regulator_not_listed'],
        ];
    }
}
