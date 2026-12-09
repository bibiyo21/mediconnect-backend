<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What Finance needs before paying a doctor: the destination account (last four digits only) and what can be paid now.
 *
 * @property array{doctor_profile_id: string, account: PayoutAccount|null, withdrawable: array{completed: int, kept: int}, currency: string, minimum_amount: int, hold_days_after_completion: int, account_change_hold_hours: int} $resource
 */
final class PayoutSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'doctor_profile_id' => $this->resource['doctor_profile_id'],
            /** @var array{id: string, doctor_profile_id: string, method: 'BANK'|'EWALLET', bank_code: string, account_name: string, last4: string, masked_number: string, status: 'ACTIVE'|'RETIRED', verification_status: 'PENDING'|'VERIFIED', set_by: string, created_at: string, verified_by: string|null, verified_at: string|null}|null The active destination, or null when none is set. */
            'account' => $this->resource['account'] === null ? null : (new PayoutAccountResource($this->resource['account']))->toArray($request),
            /** @var array{amount: int, currency: string, completed: int, kept: int} What can be paid now, past the hold and with no open refund, less what is already reserved. `completed` is earnings of completed appointments; `kept` is money the doctor keeps from a cancelled appointment (no refund, or the remainder after a partial one) or a no-show. `amount` is their sum. */
            'withdrawable' => [
                'amount' => $this->resource['withdrawable']['completed'] + $this->resource['withdrawable']['kept'], 'currency' => $this->resource['currency'],
                'completed' => $this->resource['withdrawable']['completed'], 'kept' => $this->resource['withdrawable']['kept'],
            ],
            /** @var array{amount: int, currency: string} The smallest payout. */
            'minimum_amount' => ['amount' => $this->resource['minimum_amount'], 'currency' => $this->resource['currency']],
            /** @var int Days after an appointment is completed, cancelled or marked no-show before its money can be paid out. */
            'hold_days_after_completion' => (int) $this->resource['hold_days_after_completion'],
            /** @var int Hours after the destination account is set or changed during which no payout can be made. */
            'account_change_hold_hours' => (int) $this->resource['account_change_hold_hours'],
        ];
    }
}
