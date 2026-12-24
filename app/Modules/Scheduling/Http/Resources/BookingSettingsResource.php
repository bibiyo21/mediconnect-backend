<?php

namespace App\Modules\Scheduling\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The booking settings of one policy row. Money is in centavos, shares in basis points; a setting that is null is not set.
 *
 * @property array<string, mixed> $resource
 */
final class BookingSettingsResource extends JsonResource
{
    /** @return array{approval_mode: string|null, pay_at_clinic: bool|null, desk_methods: list<string>|null, cancellation_rule: string|null, reservation_fee_type: string|null, reservation_fee_amount: int|null, reservation_fee_basis_points: int|null, reservation_fee_deductible: bool|null, followup_rule: string|null, followup_basis_points: int|null, followup_applies_to: string|null, followup_scope: string|null, followup_window_days: int|null, free_cancellation_hours: int|null} */
    public function toArray(Request $request): array
    {
        return [
            /** AUTO or MANUAL. */
            'approval_mode' => $this->resource['approval_mode'] === null ? null : (string) $this->resource['approval_mode'],
            'pay_at_clinic' => $this->resource['pay_at_clinic'] === null ? null : (bool) $this->resource['pay_at_clinic'],
            /**
             * CASH, CARD, BANK_TRANSFER, OTHER.
             *
             * @var list<string>|null
             */
            'desk_methods' => $this->resource['desk_methods'],
            /** FREE, DEADLINE or NON_REFUNDABLE. */
            'cancellation_rule' => $this->resource['cancellation_rule'] === null ? null : (string) $this->resource['cancellation_rule'],
            /** NONE, FIXED or PERCENT. */
            'reservation_fee_type' => $this->resource['reservation_fee_type'] === null ? null : (string) $this->resource['reservation_fee_type'],
            'reservation_fee_amount' => $this->resource['reservation_fee_amount'] === null ? null : (int) $this->resource['reservation_fee_amount'],
            'reservation_fee_basis_points' => $this->resource['reservation_fee_basis_points'] === null ? null : (int) $this->resource['reservation_fee_basis_points'],
            'reservation_fee_deductible' => $this->resource['reservation_fee_deductible'] === null ? null : (bool) $this->resource['reservation_fee_deductible'],
            /** STANDARD, REDUCED or WAIVED. */
            'followup_rule' => $this->resource['followup_rule'] === null ? null : (string) $this->resource['followup_rule'],
            'followup_basis_points' => $this->resource['followup_basis_points'] === null ? null : (int) $this->resource['followup_basis_points'],
            /** FOLLOW_UP_SERVICES or ANY_SERVICE. */
            'followup_applies_to' => $this->resource['followup_applies_to'] === null ? null : (string) $this->resource['followup_applies_to'],
            /** DOCTOR or CLINIC. */
            'followup_scope' => $this->resource['followup_scope'] === null ? null : (string) $this->resource['followup_scope'],
            'followup_window_days' => $this->resource['followup_window_days'] === null ? null : (int) $this->resource['followup_window_days'],
            /** Read only; shown with a DEADLINE rule. */
            'free_cancellation_hours' => $this->resource['free_cancellation_hours'] === null ? null : (int) $this->resource['free_cancellation_hours'],
        ];
    }
}
