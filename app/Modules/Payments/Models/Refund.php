<?php

namespace App\Modules\Payments\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Money going back. System refunds (SYSTEM_REASONS, architecture.md D-10, D-10a and D-10c, and booking fees increment 9) are born APPROVED; cancellation refunds are sent only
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
 * @property int $send_attempt the highest submission number used; above 1 only after Finance sent it again (D-10f). Never lowered
 * @property int|null $followed_attempt the submission whose answer counts; null means the highest
 * @property CarbonImmutable|null $watch_until until when a refused refund, or a settled one with more than one possible return, is checked hourly
 * @property string|null $review_reason why needs_review_at is set
 * @property int|null $reported_amount what the provider named for an entry whose amount cannot be booked
 * @property string|null $reported_currency
 * @property CarbonImmutable|null $resent_at
 * @property CarbonImmutable|null $returned_manually_at set when the money went back another way (D-10f)
 * @property int $returns_seen returns known to have been sent, as bits: 0 by hand, n submission n
 * @property int $returns_pending submissions the provider still has on their way, same bits
 * @property int|null $handled_amount for an entry of zero, the named amount Finance handled outside
 * @property string|null $handled_currency
 * @property int $returns_handled the returns Finance has handled outside the system (D-10g)
 * @property CarbonImmutable|null $handled_outside_at
 */
class Refund extends Model
{
    use HasUuids;

    /** Refunds the platform sends by itself, without maker-checker. */
    public const SYSTEM_REASONS = ['LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER', self::NOT_APPROVED];

    /** The booking ended without the clinic's approval: declined, unanswered or withdrawn while it waited. All of it goes back. */
    public const NOT_APPROVED = 'BOOKING_NOT_APPROVED';

    /** Refunds of a cancelled or missed booking: requested when that is recorded, decided by someone else (RefundDecisions). */
    public const CANCELLATION_REASONS = ['PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', 'PATIENT_NO_SHOW'];

    /**
     * Refunds of a booking that had the money and ended: they release the doctor's share with them, and do not make another payment of the
     * booking the one that counts.
     */
    public const BOOKING_ENDED_REASONS = [...self::CANCELLATION_REASONS, self::NOT_APPROVED];

    /** reason_note of the SERVICE_ISSUE refunds Finance settles (D-10d): money of a wrong amount, or a second charge. */
    public const SET_ASIDE = [Payment::AMOUNT_MISMATCH, 'DUPLICATE_PAYMENT'];

    /** Money went back twice (or may): sticky; only `HANDLED_OUTSIDE` (D-10g) clears it. */
    public const RETURNED_TWICE = 'RETURNED_TWICE';

    /** The provider reported money again for an entry already handled outside the system (D-10g). */
    public const REPORTED_AFTER_HANDLED = 'REPORTED_AFTER_HANDLED';

    /** The provider named an amount for an entry that had already been closed. */
    public const REPORTED_AFTER_CLOSE = 'REPORTED_AFTER_CLOSE';

    /** How long a refund that may still change is checked hourly: a refused one, or one with more than one possible return. */
    public const WATCH_DAYS = 30;

    /** The submissions that fit the bit sets (`returns_seen`, `returns_pending`, `returns_handled`). */
    public const MAX_SUBMISSIONS = 30;

    /** The provider may still have something to say about these. In the others a person decides, or decided. */
    public const FOLLOWED = ['APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED'];

    protected $guarded = ['*'];

    public function followed(): int
    {
        return $this->followed_attempt ?? $this->send_attempt ?? 1;
    }

    /**
     * The columns that flag it for a person (or, with null, clear the flag). A second return is never overwritten or cleared.
     *
     * @return array<string, mixed>
     */
    public function review(?string $why): array
    {
        return $this->review_reason === self::RETURNED_TWICE ? []
            : ['needs_review_at' => $why === null ? null : CarbonImmutable::now(), 'review_reason' => $why];
    }

    /**
     * What the books do not show against the provider's statement (D-10g): every return after the first, or the amount named for an entry
     * that could not be booked (once handled, the amount that was handled). A return only counts once sent. Null when there is nothing.
     *
     * @return array{amount: int, currency: string}|null
     */
    public function outsideBooks(): ?array
    {
        if ($this->amount === 0) {
            if ($this->handled_amount !== null) {
                return ['amount' => $this->handled_amount, 'currency' => (string) $this->handled_currency];
            }

            return $this->reported_amount === null ? null : ['amount' => $this->reported_amount, 'currency' => (string) $this->reported_currency];
        }
        $extra = substr_count(decbin($this->returns_seen), '1') - 1;
        // A refund flagged before the returns were recorded has no bits at all.
        if ($extra < 1 && ! ($this->review_reason === self::RETURNED_TWICE && $this->returns_seen === 0 && $this->returns_pending === 0)) {
            return null;
        }

        return ['amount' => $this->amount * max(1, $extra), 'currency' => (string) $this->getAttribute('currency')];
    }

    public function setAside(): bool
    {
        return $this->reason_code === 'SERVICE_ISSUE' && in_array($this->getAttribute('reason_note'), self::SET_ASIDE, true);
    }

    /** A person may decide it: a cancellation refund, or money set aside. A zero entry has nothing to return. */
    public function decidable(): bool
    {
        return in_array($this->reason_code, self::CANCELLATION_REASONS, true) || ($this->setAside() && $this->amount > 0);
    }

    /** What the provider knows a submission by. A new attempt needs a new one: a provider answers a repeated reference with the old refusal. */
    public function reference(?int $attempt = null): string
    {
        $attempt ??= $this->send_attempt ?? 1;

        return $attempt === 1 ? $this->id : $this->id.'-'.$attempt;
    }

    /**
     * Only system refunds leave without a person approving them.
     *
     * @param  Builder<Refund>  $query
     */
    public function scopeSendable(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereIn('reason_code', self::SYSTEM_REASONS)->orWhereNotNull('approved_by'));
    }

    /**
     * The one answer to "whom does reconciliation ask about now?" (docs/decisions/refund-state-model.md). A state nobody thought of is asked
     * about daily, never forgotten; only a settled refund with nothing left to find is not.
     *
     * @param  Builder<Refund>  $query
     */
    public function scopeDue(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            // Held back while the doctor may have been paid: every run, so it leaves as soon as that payout is cancelled.
            ->where(fn (Builder $back) => $back->where('status', 'APPROVED')->whereNotNull('needs_review_at'))
            ->orWhere(fn (Builder $run) => $run->where('updated_at', '<=', now()->subMinutes((int) config('payments.reconcile_after_minutes')))
                ->whereIn('status', ['APPROVED', 'PROCESSING'])->whereNull('needs_review_at'))
            ->orWhere(fn (Builder $hour) => $hour->where('updated_at', '<=', now()->subHour())
                ->where(fn (Builder $watched) => $watched->where('review_reason', self::RETURNED_TWICE)
                    ->orWhere(fn (Builder $settled) => $settled->whereIn('status', ['SUCCEEDED', 'FAILED'])
                        ->where(fn (Builder $may) => $may->where('returns_pending', '<>', 0)->orWhere('watch_until', '>', now())))))
            ->orWhere(fn (Builder $day) => $day->where('updated_at', '<=', now()->subDay())->whereIn('status', ['PROCESSING', 'FAILED'])));
    }

    /** How many submissions the provider still has on their way. */
    public function returnsOnTheirWay(): int
    {
        return substr_count(decbin($this->returns_pending), '1');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'approved_at' => 'immutable_datetime', 'rejected_at' => 'immutable_datetime', 'needs_review_at' => 'immutable_datetime', 'send_attempt' => 'integer', 'followed_attempt' => 'integer', 'reported_amount' => 'integer', 'watch_until' => 'immutable_datetime', 'resent_at' => 'immutable_datetime', 'returned_manually_at' => 'immutable_datetime', 'returns_seen' => 'integer', 'returns_handled' => 'integer', 'returns_pending' => 'integer', 'handled_amount' => 'integer', 'handled_outside_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
