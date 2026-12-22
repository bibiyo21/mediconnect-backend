<?php

namespace App\Modules\Payments\Http\Resources;

use App\Shared\ValueObjects\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one clinic owes the platform in commission. Owed and not paid: never money received.
 *
 * @property array{clinic: array{id: string, name: string}, currency: string, commission_owed: int} $resource
 */
final class ClinicBalanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'clinic' => ['id' => (string) $this->resource['clinic']['id'], 'name' => (string) $this->resource['clinic']['name']],
            'currency' => (string) $this->resource['currency'],
            /** Minor units. */
            'commission_owed' => (int) $this->resource['commission_owed'],
            'formatted' => Money::of((int) $this->resource['commission_owed'], (string) $this->resource['currency'])->format(),
        ];
    }
}
