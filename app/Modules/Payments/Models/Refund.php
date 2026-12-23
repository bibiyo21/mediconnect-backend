<?php

namespace App\Modules\Payments\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Money going back. System refunds (SYSTEM_REASONS, architecture.md D-10, D-10a and D-10c) are born APPROVED; cancellation refunds are sent only
 * after a person approves them. PROCESSING means not yet confirmed by the gateway; needs_review_at marks the ones a person must reconcile.
 *
 * @property string $id
 * @property string $payment_id
 * @property int $amount
 * @property string $currency
 * @property string $reason_code
 * @property string $status
 * @property string|null $requested_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $rejected_by
 * @property CarbonImmutable|null $rejected_at
 * @property string|null $decision_note
 * @property CarbonImmutable|null $needs_review_at
 * @property CarbonImmutable $created_at
 */
class Refund extends Model
{
    use HasUuids;

    /** Refunds the platform sends by itself, without maker-checker. */
    public const SYSTEM_REASONS = ['LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER'];

    /** Refunds of a cancelled booking: requested by the cancel, decided by someone else (RefundDecisions). */
    public const CANCELLATION_REASONS = ['PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION'];

    protected $guarded = ['*'];

    /**
     * Only system refunds leave without a person approving them.
     *
     * @param  Builder<Refund>  $query
     */
    public function scopeSendable(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('reason_code', self::SYSTEM_REASONS)->orWhereNotNull('approved_by'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'approved_at' => 'immutable_datetime', 'rejected_at' => 'immutable_datetime', 'needs_review_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
