<?php

namespace App\Modules\Payments\Models;

use App\Modules\Payments\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One payment of an appointment (database-schema.md §11). Status changes only from the gateway's own answer (PaymentSettlement).
 *
 * @property string $id
 * @property string $payable_type
 * @property string $payable_id
 * @property string $payer_user_id
 * @property string $provider
 * @property string|null $provider_payment_id
 * @property string $method
 * @property int $amount
 * @property string $currency
 * @property int $refunded_amount
 * @property PaymentStatus $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $last_verified_at
 * @property int $version
 */
class Payment extends Model
{
    use HasUuids;

    /** failure_code of a payment whose captured amount or currency is not ours. Finance owns it; nothing automatic touches it again. */
    public const AMOUNT_MISMATCH = 'AMOUNT_MISMATCH';

    protected $guarded = ['*'];

    /** Money of a wrong amount is with Finance: no other charge of this booking may be started or stay open. */
    public static function underReview(string $appointmentId): bool
    {
        return self::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)->where('failure_code', self::AMOUNT_MISMATCH)->exists();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'integer',
            'refunded_amount' => 'integer',
            'version' => 'integer',
            'expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'last_verified_at' => 'immutable_datetime',
        ];
    }
}
