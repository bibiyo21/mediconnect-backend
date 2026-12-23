<?php

namespace App\Modules\Payments\Models;

use App\Modules\Payments\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
 * @property CarbonImmutable|null $payer_cancel_requested_at set when the payer asks to cancel; cleared when the provider refuses or the payer goes on with it (D-10c)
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
        return self::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)->heldForFinance()->exists();
    }

    /** SQL: this payment's money is of a wrong amount and has not gone back yet (D-10d), nor has Finance closed an entry without an amount (D-10e). */
    public const HELD_FOR_FINANCE_SQL = "(payments.failure_code IS NOT DISTINCT FROM 'AMOUNT_MISMATCH'
        AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = payments.id AND r.status IN ('SUCCEEDED', 'CLOSED')))";

    /** @param Builder<Payment> $query */
    public function scopeHeldForFinance(Builder $query): void
    {
        $query->whereRaw(self::HELD_FOR_FINANCE_SQL);
    }

    /**
     * The payer asked to cancel this payment and nothing took it back: money that arrives goes back in full (D-10c). That includes a
     * payment still open here because the provider's answer was lost.
     */
    public function givenUpByPayer(): bool
    {
        return $this->payer_cancel_requested_at !== null;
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
            'payer_cancel_requested_at' => 'immutable_datetime',
        ];
    }
}
