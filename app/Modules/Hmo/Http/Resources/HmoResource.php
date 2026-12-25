<?php

namespace App\Modules\Hmo\Http\Resources;

use App\Modules\Hmo\Models\Hmo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization as patients see it: only active, VERIFIED ones are ever shown (D-29), so nothing here says "unverified". `redirected_from`
 * is set when the id asked for was merged into this one.
 *
 * @property array{hmo: Hmo, redirected_from: string|null} $resource
 */
final class HmoResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $hmo = $this->resource['hmo'];

        return [
            'id' => $hmo->id,
            'name' => $hmo->canonical_name,
            'organization_type' => $hmo->organization_type,
            /** True when the regulator's register does not list this organization: show a warning. It cannot be used for a new visit (`hmo_not_on_register`). */
            'regulator_not_listed' => $hmo->regulatory_status === 'NOT_LISTED',
            /** @var string|null */
            'redirected_from' => $this->resource['redirected_from'],
        ];
    }
}
