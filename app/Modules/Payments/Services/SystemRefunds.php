<?php

namespace App\Modules\Payments\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a refund that may leave (a system one, or one a person approved) and follows it until the gateway confirms or refuses it. Safe to
 * repeat: the gateway is asked what it already has before anything is submitted and is idempotent on the refund id; the ledger takes one
 * posting per refund. Nothing says SUCCEEDED (state, ledger or notice) before the gateway does. A refund that is refused, cannot be sent
 * or stays unconfirmed past the deadline is flagged for a person and no longer retried by reconciliation. The one exception: an APPROVED
 * refund held back because the doctor's share may sit in a payout (DOCTOR_ALREADY_PAID) is retried, and goes out once that payout is cancelled.
 */
final class SystemRefunds
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentLedger $ledger,
        private readonly PaymentNotices $notices,
        private readonly RecordsAudit $audit,
        private readonly PayoutCoverage $payouts,
    ) {}

    public function send(string $refundId): void
    {
        $settled = fn ($q) => $q->whereNotNull('returned_manually_at')->orWhereIn('status', ['SUCCEEDED', 'FAILED']);
        if (Refund::query()->whereKey($refundId)->where($settled)->exists()) {
            $this->watch($refundId);

            return;
        }
        $mine = fn () => Refund::query()->whereKey($refundId)->sendable();
        // The first send is the last moment the money can be held back: past it the gateway may already have paid the patient. The check and
        // the move to PROCESSING happen under the doctor's lock, so a payout cannot be created between them.
        $started = DB::transaction(function () use ($refundId, $mine) {
            $paymentId = Refund::query()->whereKey($refundId)->where('status', 'APPROVED')->value('payment_id');
            if (is_string($paymentId)) {
                $doctor = $this->payouts->doctorOf($paymentId);
                if ($doctor !== null) {
                    $this->payouts->lockDoctor($doctor);
                }
                $refund = Refund::query()->whereKey($refundId)->where('status', 'APPROVED')->lockForUpdate()->first();
                if ($refund !== null && $this->payouts->refusal($paymentId, $refund) !== null) {
                    $this->flag($refundId, 'DOCTOR_ALREADY_PAID');

                    return false;
                }
                // Held back at an earlier send and the blocking payout is gone (cancelled): clear the flag and send it now (B-L2). An APPROVED
                // refund is flagged only here, so this never clears a flag a person must look at.
                if ($refund?->needs_review_at !== null) {
                    $refund->forceFill($refund->review(null))->save();
                    $this->audit->record('refunds.unblocked', 'refund', $refundId, system: true);
                }
            }

            return $mine()->where('status', 'APPROVED')->update(['status' => 'PROCESSING', 'updated_at' => now()]) === 1;
        });
        if ($started) {
            $this->audit->record('refunds.processing', 'refund', $refundId, system: true);
        } elseif (Refund::query()->whereKey($refundId)->where('status', 'APPROVED')->whereNotNull('needs_review_at')->exists()
            || $mine()->where('status', 'PROCESSING')->update(['updated_at' => now()]) === 0) {
            return;
        }
        $refund = Refund::query()->findOrFail($refundId);
        $payment = Payment::query()->findOrFail($refund->payment_id);
        if ($payment->provider !== $this->gateway->key()) {
            $this->flag($refund->id, 'PROVIDER_NOT_CONFIGURED');

            return;
        }
        try {
            // Never two returns: every number used is asked about first, and one the provider holds is followed instead of sending.
            $answers = $this->answers($refund, $payment);
            $attempt = $refund->followed();
            // Only the newest number is ever submitted, and a flagged refund is only asked about.
            if ($this->held($answers) === [] && ! isset($answers[$attempt]) && $attempt === $refund->send_attempt && $refund->needs_review_at === null) {
                $answers[$attempt] = $this->gateway->refundPayment((string) $payment->provider_payment_id, $refund->reference($attempt), $refund->amount, $refund->currency);
            }
        } catch (Throwable $e) {
            if (! $this->overdue($refund)) {
                throw $e;
            }
            report($e);
            $this->flag($refund->id, 'UNCONFIRMED');

            return;
        }
        $this->settle($refund, $answers);
        $refund->refresh();
        if ($refund->status === 'PROCESSING' && $this->overdue($refund)) {
            $this->flag($refund->id, 'UNCONFIRMED');
        }
    }

    /** Past the deadline, which starts again when the refund is sent again or follows another submission. */
    private function overdue(Refund $refund): bool
    {
        return ($refund->resent_at ?? $refund->approved_at ?? $refund->created_at)->lte(CarbonImmutable::now()->subHours((int) config('payments.refund_review_after_hours')));
    }

    /**
     * Before Finance sends a refused return again or records it as made another way (D-10f): if the provider holds any earlier
     * submission after all (sent, or on its way), the refund follows that answer and true is returned.
     */
    public function adopt(string $refundId): bool
    {
        $refund = Refund::query()->findOrFail($refundId);
        if ($refund->status !== 'FAILED') {
            return false;
        }
        $answers = $this->answers($refund, Payment::query()->findOrFail($refund->payment_id));
        if ($this->held($answers) === []) {
            return false;
        }
        $this->settle($refund, $answers);

        return true;
    }

    /** D-10g: asks the provider what it holds, so that a request and its approval count every return known now. */
    public function recordReturns(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        $this->settle($refund, $this->answers($refund, Payment::query()->findOrFail($refund->payment_id)));
    }

    /**
     * Puts the refund in the state its returns call for: the state table in financial-ledger.md §4.0.1. A return the provider has sent stays
     * counted (`returns_seen`); one on its way (`returns_pending`) is taken off when it is refused. FAILED means the provider holds nothing,
     * so a refused refund it holds after all is followed again. All in one transaction under the doctor, payment and refund locks, so neither
     * a stop nor an approval can come in between.
     *
     * @param  Refund  $asked  as it was when the provider was asked
     * @param  array<int, GatewayRefund>  $answers  the provider's answer for every submission it knows
     */
    private function settle(Refund $asked, array $answers): void
    {
        DB::transaction(function () use ($asked, $answers) {
            $doctor = $this->payouts->doctorOf($asked->payment_id);
            if ($doctor !== null) {
                $this->payouts->lockDoctor($doctor); // doctor, then payment, then refund: the order of every refund path
            }
            $payment = Payment::query()->whereKey($asked->payment_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::query()->whereKey($asked->id)->lockForUpdate()->firstOrFail();
            $held = $this->held($answers);

            $sent = $refund->returns_seen | ($refund->returned_manually_at !== null ? 1 : 0);
            $pending = 0;
            foreach ($held as $attempt => $answer) {
                $answer->status === 'SUCCEEDED' ? $sent |= 1 << $attempt : $pending |= 1 << $attempt;
            }
            $refund->forceFill(['returns_seen' => $sent, 'returns_pending' => $pending & ~$sent])->save();

            if ($held !== []) {
                $this->follow($refund, $held, $asked->send_attempt);
            }
            // An answer about another submission says nothing about the one that is followed.
            $answer = $answers[$refund->followed()] ?? null;
            if ($refund->status === 'PROCESSING' && $answer !== null) {
                $this->apply($refund, $payment, $doctor, $answer);
            }
            $this->review($refund);
        });
    }

    /**
     * Follows one the provider has sent, else the one followed already, else the first on its way. The caller holds the locks.
     *
     * @param  non-empty-array<int, GatewayRefund>  $held
     */
    private function follow(Refund $refund, array $held, int $askedUpTo): void
    {
        $from = array_filter($held, fn (GatewayRefund $a) => $a->status === 'SUCCEEDED') ?: $held;
        $attempt = isset($from[$refund->followed()]) ? $refund->followed() : array_key_first($from);
        if ($refund->status === 'FAILED') {
            $refund->forceFill(['status' => 'PROCESSING', 'followed_attempt' => $attempt, 'resent_at' => now(),
                'watch_until' => now()->addDays(Refund::WATCH_DAYS), ...$refund->review(null)])->save();
            $this->withdraw($refund->id, [FinanceActions::RESEND, FinanceActions::MANUAL_RETURN], 'The provider has the refund.');
            $this->audit->record('refunds.reopened', 'refund', $refund->id, ['why' => 'PROVIDER_HAS_IT'], system: true);
        } elseif ($refund->status === 'PROCESSING' && $attempt !== $refund->followed() && $refund->send_attempt === $askedUpTo) {
            // Following another submission starts a new deadline.
            $refund->forceFill(['followed_attempt' => $attempt, 'resent_at' => now()])->save();
        }
    }

    /** Flags a refund with two or more returns, one of them not handled outside (D-10g), or clears that flag. The caller holds the locks. */
    private function review(Refund $refund): void
    {
        $all = $refund->returns_seen | $refund->returns_pending;
        if ($refund->status !== 'FAILED' && ($all & ($all - 1)) !== 0 && ($all & ~$refund->returns_handled) !== 0) {
            $this->flag($refund->id, Refund::RETURNED_TWICE);
        } elseif ($refund->review_reason === Refund::RETURNED_TWICE) {
            $refund->forceFill($this->reviewLeft($refund))->save();
            // A waiting request to handle it outside no longer applies, and must not block the next request.
            $this->withdraw($refund->id, [FinanceActions::HANDLED_OUTSIDE], 'The returns no longer add up to two.');
            $this->audit->record('refunds.review_cleared', 'refund', $refund->id, ['why' => Refund::RETURNED_TWICE, 'now' => $refund->review_reason], system: true);
        } elseif ($refund->status === 'FAILED') {
            $this->flag($refund->id, 'REFUSED');
        }
    }

    /**
     * The review columns once RETURNED_TWICE is cleared or handled: the reason that still holds without it, so that an older one is not lost.
     * (UNCONFIRMED comes back by itself: send() flags a refund past its deadline.) The caller holds the doctor's lock.
     *
     * @return array{needs_review_at: CarbonImmutable|null, review_reason: string|null}
     */
    public function reviewLeft(Refund $refund): array
    {
        $doctor = $refund->status === 'SUCCEEDED' ? $this->payouts->doctorOf($refund->payment_id) : null;
        $why = match (true) {
            $refund->status === 'FAILED' => 'REFUSED',
            $doctor !== null && $this->payouts->balance($doctor, $refund->currency) < 0 => 'DOCTOR_PAYABLE_NEGATIVE',
            default => null,
        };

        return ['needs_review_at' => $why === null ? null : CarbonImmutable::now(), 'review_reason' => $why];
    }

    /**
     * Ends a waiting request that no longer applies.
     *
     * @param  list<string>  $actions
     */
    private function withdraw(string $refundId, array $actions, string $note): void
    {
        DB::table('refund_actions')->where('refund_id', $refundId)->whereIn('action', $actions)->where('status', 'PENDING')
            ->update(['status' => 'REJECTED', 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now()]);
    }

    /** @return array<int, GatewayRefund> by number, what the provider says about every submission ever used that it knows */
    private function answers(Refund $refund, Payment $payment): array
    {
        $answers = [];
        for ($attempt = 1; $attempt <= $refund->send_attempt; $attempt++) {
            $answers[$attempt] = $this->gateway->refundStatus((string) $payment->provider_payment_id, $refund->reference($attempt));
        }

        return array_filter($answers);
    }

    /**
     * @param  array<int, GatewayRefund>  $answers
     * @return array<int, GatewayRefund> those the provider has sent or is still sending
     */
    private function held(array $answers): array
    {
        return array_filter($answers, fn (GatewayRefund $a) => $a->status !== 'FAILED');
    }

    /**
     * A settled refund that could still go back twice: sent more than once, or recorded as made another way. The books keep one return
     * (one posting per refund); a second one cannot be taken back from here, so it is put in front of a person.
     */
    private function watch(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        $payment = Payment::query()->findOrFail($refund->payment_id);
        if (($refund->returned_manually_at === null && $refund->send_attempt === 1) || $payment->provider !== $this->gateway->key()) {
            return;
        }
        Refund::query()->whereKey($refundId)->update(['updated_at' => now()]);
        $this->settle($refund, $this->answers($refund, $payment));
    }

    /** Applies the provider's answer about the submission that is followed. The caller holds the locks. */
    private function apply(Refund $refund, Payment $payment, ?string $doctor, GatewayRefund $answer): void
    {
        // An answer without an id never erases the one we already have.
        $reference = $answer->providerRefundId ?? $refund->getAttribute('provider_refund_id');
        if ($answer->status === 'FAILED') {
            $refund->forceFill(['status' => 'FAILED', 'provider_refund_id' => $reference, ...$refund->review('REFUSED')])->save();
            $this->audit->record('refunds.failed', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
            Log::critical('The gateway refused a refund', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
            $this->notices->refundFailed($payment);
            $this->notices->needsReview($refund->id);

            return;
        }
        if ($answer->status === 'PENDING') {
            if ($refund->getAttribute('provider_refund_id') === null && $answer->providerRefundId !== null) {
                $refund->forceFill(['provider_refund_id' => $answer->providerRefundId])->save();
                $this->audit->record('refunds.pending', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
            }

            return;
        }
        $refund->forceFill(['status' => 'SUCCEEDED', 'provider_refund_id' => $reference,
            'watch_until' => $refund->send_attempt > 1 ? CarbonImmutable::now()->addDays(Refund::WATCH_DAYS) : null, ...$refund->review(null)])->save();
        // A wrong amount was never captured: the payment stays FAILED, and what went back may exceed its price or be another currency,
        // which refunded_amount cannot hold. The books and the refund row carry it (D-10d).
        if ($refund->getAttribute('reason_note') !== Payment::AMOUNT_MISMATCH) {
            $total = $payment->refunded_amount + $refund->amount;
            $payment->forceFill(['refunded_amount' => $total, 'version' => $payment->version + 1,
                'status' => $total >= $payment->amount ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded])->save();
        }
        if (in_array($refund->reason_code, Refund::CANCELLATION_REASONS, true)) {
            $this->ledger->releaseDoctorShare($refund, (string) $reference);
        }
        $this->ledger->refund($refund, (string) $reference);
        // The gateway has already paid the patient, so this cannot be refused: it can only be made loud. The checks before the first send
        // make it unreachable; if it ever happens a person reconciles it.
        if ($doctor !== null && $this->payouts->balance($doctor, $refund->currency) < 0) {
            $refund->forceFill($refund->review('DOCTOR_PAYABLE_NEGATIVE'))->save();
            $this->audit->record('refunds.needs_review', 'refund', $refund->id, ['why' => 'DOCTOR_PAYABLE_NEGATIVE'], system: true);
            Log::critical('A refund drove a doctor balance below zero', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
            $this->notices->needsReview($refund->id);
        }
        $this->audit->record('refunds.succeeded', 'refund', $refund->id, ['payment_id' => $payment->id, 'amount' => $refund->amount], system: true);
        $this->notices->refunded($payment);
    }

    /** Leaves the status as the truth we have and puts the refund on the reconciliation list, once. A second return overrides any reason. */
    private function flag(string $refundId, string $why): void
    {
        $query = Refund::query()->whereKey($refundId);
        $why === Refund::RETURNED_TWICE
            ? $query->where(fn ($q) => $q->whereNull('review_reason')->orWhere('review_reason', '<>', $why))
            : $query->whereNull('needs_review_at');
        if ($query->update(['needs_review_at' => now(), 'review_reason' => $why]) === 0) {
            return;
        }
        $this->audit->record('refunds.needs_review', 'refund', $refundId, ['why' => $why], system: true);
        Log::critical('A refund needs manual reconciliation', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refundId, 'why' => $why]);
        $this->notices->needsReview($refundId);
    }
}
