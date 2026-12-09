<?php

namespace App\Modules\Payouts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One manual bank transfer to a doctor (D-08): DRAFT, then APPROVED by someone other than its creator, then PAID with the bank's reference,
 * or CANCELLED before that. PROCESSING and FAILED belong to a future gateway rail and are not used. The money is reserved in the ledger
 * when the payout is created, so the amount is already out of the doctor's withdrawable balance while it waits.
 *
 * @property string $id
 * @property string $doctor_profile_id
 * @property string $payout_account_id
 * @property int $net_amount
 * @property string $currency
 * @property string $status
 * @property string $created_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $approval_note
 * @property string|null $paid_by
 * @property CarbonImmutable|null $paid_at
 * @property string|null $external_reference
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int $version
 * @property CarbonImmutable $created_at
 */
class DoctorPayout extends Model
{
    use HasUuids;

    public const OPEN = ['DRAFT', 'APPROVED'];

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'net_amount' => 'integer', 'version' => 'integer', 'approved_at' => 'immutable_datetime', 'paid_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
        ];
    }
}
