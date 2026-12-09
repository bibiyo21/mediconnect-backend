<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payout: identifiers, amounts, codes and times, and the destination as bank, holder and last four digits. Never the account number.
 * Approval and cancellation notes are for finance roles; a doctor reading their own payout does not get them.
 *
 * @property array{payout: DoctorPayout, account: PayoutAccount|null, doctor_name: string|null, global: bool, can_approve: bool} $resource
 */
final class PayoutResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $payout = $this->resource['payout'];
        $account = $this->resource['account'];
        $global = $this->resource['global'];

        return [
            'id' => $payout->id,
            'doctor_profile_id' => $payout->doctor_profile_id,
            /** @var string|null */
            'doctor_name' => $this->resource['doctor_name'],
            'amount' => ['amount' => (int) $payout->net_amount, 'currency' => $payout->currency],
            /** @var 'DRAFT'|'APPROVED'|'PROCESSING'|'PAID'|'FAILED'|'CANCELLED' DRAFT is waiting for a second person to approve. PROCESSING and FAILED are reserved for a future gateway rail. */
            'status' => $payout->status,
            'account' => $account === null ? null : [
                'method' => $account->method,
                'bank_code' => $account->bank_code,
                'account_name' => $account->account_name_encrypted,
                'last4' => $account->account_last4,
                'masked_number' => '•••• '.$account->account_last4,
                'status' => $account->status,
                /** @var 'PENDING'|'VERIFIED' */
                'verification_status' => $account->verified_at === null ? 'PENDING' : 'VERIFIED',
            ],
            'created_by' => $global ? $payout->created_by : null,
            'created_at' => $payout->created_at->utc()->toIso8601ZuluString(),
            /** @var string|null */
            'approved_by' => $global ? $payout->approved_by : null,
            /** @var string|null */
            'approved_at' => $payout->approved_at?->utc()->toIso8601ZuluString(),
            /** @var string|null Why it was approved; finance roles only. */
            'approval_note' => $global ? $payout->approval_note : null,
            /** @var string|null */
            'paid_at' => $payout->paid_at?->utc()->toIso8601ZuluString(),
            /** @var string|null The bank's reference of the transfer. */
            'bank_reference' => $payout->external_reference,
            /** @var string|null */
            'cancelled_at' => $payout->cancelled_at?->utc()->toIso8601ZuluString(),
            /** @var string|null Why it was cancelled; finance roles only. */
            'cancel_reason' => $global ? $payout->cancel_reason : null,
            /** @var bool Whether the caller may approve it now (a different person from its creator, and not the payee). */
            'can_approve' => $this->resource['can_approve'],
        ];
    }
}
