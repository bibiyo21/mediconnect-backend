<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What Finance needs before paying a doctor: the destination account (last four digits only) and what can be paid now.
 *
 * @property array{doctor_profile_id: string, account: PayoutAccount|null, withdrawable: int, currency: string, minimum_amount: int, hold_days_after_completion: int, account_change_hold_hours: int} $resource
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
            /** @var array{amount: int, currency: string} What can be paid now: earnings of completed appointments past the hold, with no open refund, less what is already reserved. */
            'withdrawable' => ['amount' => $this->resource['withdrawable'], 'currency' => $this->resource['currency']],
            /** @var array{amount: int, currency: string} The smallest payout. */
            'minimum_amount' => ['amount' => $this->resource['minimum_amount'], 'currency' => $this->resource['currency']],
            /** @var int Days after an appointment is completed before its money can be paid out. */
            'hold_days_after_completion' => (int) $this->resource['hold_days_after_completion'],
            /** @var int Hours after the destination account is set or changed during which no payout can be made. */
            'account_change_hold_hours' => (int) $this->resource['account_change_hold_hours'],
        ];
    }
}
