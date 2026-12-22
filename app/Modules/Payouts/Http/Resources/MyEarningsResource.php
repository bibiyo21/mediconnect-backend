<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A doctor's own balance and payout destination. The account number is never returned, nor the ids of the finance staff who set it.
 *
 * @property array{account: PayoutAccount|null, withdrawable: array{completed: int, kept: int, on_hold: int, open_refunds: int}, currency: string, minimum_amount: int, hold_days_after_completion: int} $resource
 */
final class MyEarningsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $account = $this->resource['account'];
        $parts = $this->resource['withdrawable'];

        return [
            /** @var array{amount: int, currency: string, completed: int, kept: int} What can be paid now, past the hold, less what is already reserved. `completed` is from completed visits, `kept` from cancelled or missed ones. */
            'withdrawable' => ['amount' => $parts['completed'] + $parts['kept'], 'currency' => $this->resource['currency'], 'completed' => $parts['completed'], 'kept' => $parts['kept']],
            /** @var array{amount: int, currency: string} Earned, but the hold after the visit has not passed. Not part of `withdrawable`. */
            'on_hold' => ['amount' => $parts['on_hold'], 'currency' => $this->resource['currency']],
            /** @var array{amount: int, currency: string} Your share of payments whose refund is not settled yet. Not part of `withdrawable`; some or all may be returned to the patient. */
            'open_refunds' => ['amount' => $parts['open_refunds'], 'currency' => $this->resource['currency']],
            /** @var array{amount: int, currency: string} The smallest payout. */
            'minimum_amount' => ['amount' => $this->resource['minimum_amount'], 'currency' => $this->resource['currency']],
            /** @var int Days after a visit ends before its money can be paid out. */
            'hold_days_after_completion' => (int) $this->resource['hold_days_after_completion'],
            /** @var array{method: 'BANK'|'EWALLET', bank_code: string, account_name: string, last4: string, masked_number: string, verification_status: 'PENDING'|'VERIFIED'}|null */
            'account' => $account === null ? null : [
                'method' => $account->method, 'bank_code' => $account->bank_code, 'account_name' => $account->account_name_encrypted,
                'last4' => $account->account_last4, 'masked_number' => '•••• '.$account->account_last4,
                'verification_status' => $account->verified_at === null ? 'PENDING' : 'VERIFIED',
            ],
        ];
    }
}
