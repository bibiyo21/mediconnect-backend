<?php

namespace App\Modules\Payments\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Money going back. Only the system refunds (SYSTEM_REASONS, architecture.md D-10 and D-10a) are sent here; requests and maker-checker
 * approval come later. PROCESSING means not yet confirmed by the gateway; needs_review_at marks the ones a person must reconcile.
 *
 * @property string $id
 * @property string $payment_id
 * @property int $amount
 * @property string $currency
 * @property string $reason_code
 * @property string $status
 * @property CarbonImmutable|null $needs_review_at
 * @property CarbonImmutable $created_at
 */
class Refund extends Model
{
    use HasUuids;

    /** Refunds the platform sends by itself, without maker-checker. */
    public const SYSTEM_REASONS = ['LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING'];

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'needs_review_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
