<?php

namespace App\Modules\Payouts\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a doctor's money is sent by hand (D-08). The number and the holder's name are encrypted; only the last four digits are ever shown.
 * Rows never change except to retire (a new destination is a new row), so a payout's destination cannot move under it.
 *
 * @property string $id
 * @property string $doctor_profile_id
 * @property string $method
 * @property string $bank_code
 * @property string $account_name_encrypted
 * @property string $account_number_encrypted
 * @property string $account_number_hash
 * @property string $account_last4
 * @property string $status
 * @property string $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $verified_at
 * @property string|null $verified_by
 */
class PayoutAccount extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    protected $hidden = ['account_name_encrypted', 'account_number_encrypted', 'account_number_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['account_name_encrypted' => 'encrypted', 'account_number_encrypted' => 'encrypted', 'created_at' => 'immutable_datetime', 'retired_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime'];
    }
}
