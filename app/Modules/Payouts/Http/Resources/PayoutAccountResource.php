<?php

namespace App\Modules\Payouts\Http\Resources;

use App\Modules\Payouts\Models\PayoutAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payout destination as Finance sees it: the bank, the holder's name and the last four digits. The full number is never returned.
 *
 * @property PayoutAccount $resource
 */
final class PayoutAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'doctor_profile_id' => $this->resource->doctor_profile_id,
            /** @var 'BANK'|'EWALLET' */
            'method' => $this->resource->method,
            'bank_code' => $this->resource->bank_code,
            'account_name' => $this->resource->account_name_encrypted,
            /** @var string The last four digits only, for example `1234`. */
            'last4' => $this->resource->account_last4,
            /** @var string Display form, for example `•••• 1234`. */
            'masked_number' => '•••• '.$this->resource->account_last4,
            /** @var 'ACTIVE'|'RETIRED' */
            'status' => $this->resource->status,
            /** @var 'PENDING'|'VERIFIED' PENDING until a second person verifies it; nothing is paid to a PENDING account. */
            'verification_status' => $this->resource->verified_at === null ? 'PENDING' : 'VERIFIED',
            /** @var string The finance user who set this account. */
            'set_by' => $this->resource->created_by,
            'created_at' => $this->resource->created_at->utc()->toIso8601ZuluString(),
            /** @var string|null The finance user who verified it. */
            'verified_by' => $this->resource->verified_by,
            /** @var string|null When it was verified. */
            'verified_at' => $this->resource->verified_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
