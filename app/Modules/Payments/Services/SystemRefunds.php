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
 * Sends a refund that may leave (a system one, or one a person approved) and follows it until the gateway confirms or refuses it. What every
 * state means and what every answer does is in docs/decisions/refund-state-model.md. Safe to repeat: one check asks about every submission
 * before anything is submitted, the gateway is idempotent on the refund id, and the ledger takes one posting per refund. Nothing says
 * SUCCEEDED (state, ledger or notice) before the gateway does. Refund::due() decides when the next check is.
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

    /** One check: asks the provider what it holds, submits the refund if it never received it, and applies the answers. */
    public function send(string $refundId): void
    {
        // Every check puts the refund at the back of the queue, so one that cannot move never holds up the others.
        $followed = Refund::query()->whereKey($refundId)->sendable()->whereIn('status', Refund::FOLLOWED)->update(['updated_at' => now()]);
        if ($followed === 0 || ! $this->start($refundId)) {
            return;
        }
        $refund = Refund::query()->findOrFail($refundId);
        $payment = Payment::query()->findOrFail($refund->payment_id);
        if ($payment->provider !== $this->gateway->key()) {
            $this->flag($refund->id, 'PROVIDER_NOT_CONFIGURED');

            return;
        }
        try {
            $answers = $this->answers($refund, $payment);
            $submit = $this->neverReceived($refund, $answers);
            if ($submit) {
                $answers[$refund->send_attempt] = $this->gateway->refundPayment((string) $payment->provider_payment_id, $refund->reference(), $refund->amount, $refund->currency);
            }
        } catch (Throwable $e) {
            // Not an answer: nothing changes. Past the deadline an open refund is put in front of a person instead of failing the job.
            if ($refund->status !== 'PROCESSING' || ! $this->overdue($refund)) {
                throw $e;
            }
            report($e);
            $this->flag($refund->id, 'UNCONFIRMED');

            return;
        }
        $this->settle($refund, $answers, $submit);
    }

    /**
     * Moves an APPROVED refund to PROCESSING; true when there is something to ask about. The first send is the last moment the money can be
     * held back: past it the gateway may already have paid the patient. The check and the move happen under the doctor's lock, so a payout
     * cannot be created between them.
     */
    private function start(string $refundId): bool
    {
        return DB::transaction(function () use ($refundId) {
            $paymentId = Refund::query()->whereKey($refundId)->where('status', 'APPROVED')->value('payment_id');
            if (! is_string($paymentId)) {
                return true;
            }
            $doctor = $this->payouts->doctorOf($paymentId);
            if ($doctor !== null) {
                $this->payouts->lockDoctor($doctor);
            }
            $refund = Refund::query()->whereKey($refundId)->where('status', 'APPROVED')->lockForUpdate()->first();
            if ($refund === null) {
                return true; // another worker started it
            }
            if ($this->payouts->refusal($paymentId, $refund) !== null) {
                $this->flag($refundId, 'DOCTOR_ALREADY_PAID');

                return false;
            }
            // Held back at an earlier send and the blocking payout is gone (cancelled): clear the flag and send it now (B-L2). An APPROVED
            // refund is flagged only here, so this never clears a flag a person must look at.
            if ($refund->needs_review_at !== null) {
                $refund->forceFill($refund->review(null));
                $this->audit->record('refunds.unblocked', 'refund', $refundId, system: true);
            }
            $refund->forceFill(['status' => 'PROCESSING'])->save();
            $this->audit->record('refunds.processing', 'refund', $refundId, system: true);

            return true;
        });
    }

    /**
     * Whether the newest submission must be made (again, under the same reference): the provider was asked about every number and holds none,
     * never held one that we know of, and says of the newest, which was not refused before, that it never received it.
     *
     * Flagged or not (D-10a, owner 2026-12-24).
     *
     * @param  array<int, GatewayRefund>  $answers
     */
    private function neverReceived(Refund $refund, array $answers): bool
    {
        return $refund->status === 'PROCESSING'
            && ($refund->returns_seen | $refund->returns_pending) === 0 && $this->held($answers) === []
            && ! isset($answers[$refund->send_attempt]) && $refund->followed() === $refund->send_attempt;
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
     * Applies the answers to the stored facts, and then puts the refund in the state the facts call for (refund-state-model.md section 2.1).
     * A return the provider has sent stays counted (`returns_seen`); one on its way (`returns_pending`) is taken off only when it is sent or
     * refused, never because the provider no longer knows it. All in one transaction under the doctor, payment and refund locks, so neither a
     * stop nor an approval can come in between; facts and status are saved in one UPDATE, as the CHECK on FAILED needs.
     *
     * @param  Refund  $asked  as it was when the provider was asked
     * @param  array<int, GatewayRefund>  $answers  the provider's answer for every submission it knows
     * @param  bool  $submitted  whether the newest submission was made just now
     */
    private function settle(Refund $asked, array $answers, bool $submitted = false): void
    {
        DB::transaction(function () use ($asked, $answers, $submitted) {
            $doctor = $this->payouts->doctorOf($asked->payment_id);
            if ($doctor !== null) {
                $this->payouts->lockDoctor($doctor); // doctor, then payment, then refund: the order of every refund path
            }
            $payment = Payment::query()->whereKey($asked->payment_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::query()->whereKey($asked->id)->lockForUpdate()->firstOrFail();

            [$sent, $onTheWay] = [$refund->returns_seen | ($refund->returned_manually_at !== null ? 1 : 0), $refund->returns_pending];
            foreach ($answers as $attempt => $answer) {
                match ($answer->status) {
                    'SUCCEEDED' => $sent |= 1 << $attempt,
                    'PENDING' => $onTheWay |= 1 << $attempt,
                    'FAILED' => $onTheWay &= ~(1 << $attempt),
                };
            }
            $refund->forceFill(['returns_seen' => $sent, 'returns_pending' => $onTheWay & ~$sent]);
            if (in_array($refund->status, ['PROCESSING', 'FAILED'], true)) {
                $this->move($refund, $payment, $answers, $submitted, $asked->send_attempt);
            }
            $refund->save();
            if ($refund->status !== 'APPROVED') { // sent again meanwhile: its own check judges it
                $this->review($refund);
            }
        });
    }

    /**
     * The status the facts call for: sent, else on its way, else refused if the followed submission was, else still open. The caller holds the
     * locks and saves.
     *
     * @param  array<int, GatewayRefund>  $answers
     */
    private function move(Refund $refund, Payment $payment, array $answers, bool $submitted, int $askedUpTo): void
    {
        // Not when another check has settled or refused it meanwhile, or it has been sent again since.
        if ($submitted && $refund->status === 'PROCESSING' && $refund->send_attempt === $askedUpTo) {
            // It has only now reached the provider: a flag from before no longer holds, and the deadline starts again.
            $refund->forceFill(['resent_at' => now(), ...$refund->review(null)]);
        }
        $held = $refund->returns_seen & ~1 ?: $refund->returns_pending;
        if ($held !== 0) {
            $this->follow($refund, $held, $askedUpTo);
        }
        $answer = $answers[$refund->followed()] ?? null;
        // The flag is true: it does not survive an answer about this refund.
        if ($refund->review_reason === 'PROVIDER_NOT_CONFIGURED' && ($answer !== null || $held !== 0)) {
            $refund->forceFill($refund->review(null));
        }
        // An answer without an id never erases the one we already have.
        $reference = $answer->providerRefundId ?? $refund->getAttribute('provider_refund_id');
        if ($refund->returns_seen !== 0) {
            $refund->forceFill(['provider_refund_id' => $reference]);
            $this->book($refund, $payment, (string) $reference);
            $this->audit->record('refunds.succeeded', 'refund', $refund->id, ['payment_id' => $payment->id, 'amount' => $refund->amount], system: true);
        } elseif ($refund->returns_pending !== 0) {
            if ($refund->getAttribute('provider_refund_id') === null && $reference !== null) {
                $refund->forceFill(['provider_refund_id' => $reference]);
                $this->audit->record('refunds.pending', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
            }
        } elseif ($refund->status === 'PROCESSING' && $answer?->status === 'FAILED') {
            $refund->forceFill(['status' => 'FAILED', 'provider_refund_id' => $reference, 'watch_until' => now()->addDays(Refund::WATCH_DAYS), ...$refund->review('REFUSED')])->save();
            $this->audit->record('refunds.failed', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
            Log::critical('The gateway refused a refund', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
            $this->notices->refundFailed($payment);
            $this->notices->needsReview($refund->id);
        }
    }

    /**
     * Follows one the provider has sent, else the one followed already, else the first on its way. Following another one, or a refused refund
     * the provider holds after all, starts a new deadline. The caller holds the locks and saves.
     *
     * @param  int  $held  the bits to choose from, not 0
     */
    private function follow(Refund $refund, int $held, int $askedUpTo): void
    {
        $attempt = $refund->followed();
        if (($held >> $attempt & 1) === 0) {
            for ($attempt = 1; ($held >> $attempt & 1) === 0; $attempt++);
        }
        if ($refund->status === 'FAILED') {
            $refund->forceFill(['status' => 'PROCESSING', 'followed_attempt' => $attempt, 'resent_at' => now(), ...$refund->review(null)]);
            $this->withdraw($refund->id, [FinanceActions::RESEND, FinanceActions::MANUAL_RETURN], 'The provider has the refund.');
            $this->audit->record('refunds.reopened', 'refund', $refund->id, ['why' => 'PROVIDER_HAS_IT'], system: true);
        } elseif ($attempt !== $refund->followed() && $refund->send_attempt === $askedUpTo) {
            $refund->forceFill(['followed_attempt' => $attempt, 'resent_at' => now()]);
        }
    }

    /**
     * Settles the refund: its one REFUND posting, the payment's total and the patient's notice, for a return by the provider and one by hand.
     * The caller holds the doctor, payment and refund locks and has filled in the facts.
     */
    public function book(Refund $refund, Payment $payment, string $reference, bool $byHand = false): void
    {
        $refund->forceFill(['status' => 'SUCCEEDED', 'watch_until' => $byHand || $refund->send_attempt > 1 ? now()->addDays(Refund::WATCH_DAYS) : null,
            ...$refund->review(null)])->save();
        // A wrong amount was never captured: the payment stays FAILED, and what went back may exceed its price or be another currency,
        // which refunded_amount cannot hold. The books and the refund row carry it (D-10d).
        if ($refund->getAttribute('reason_note') !== Payment::AMOUNT_MISMATCH) {
            $total = $payment->refunded_amount + $refund->amount;
            $payment->forceFill(['refunded_amount' => $total, 'version' => $payment->version + 1,
                'status' => $total >= $payment->amount ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded])->save();
        }
        if (in_array($refund->reason_code, Refund::BOOKING_ENDED_REASONS, true)) {
            $this->ledger->releaseDoctorShare($refund, $reference);
        }
        $byHand ? $this->ledger->manualReturn($refund, $reference) : $this->ledger->refund($refund, $reference);
        // The money has already gone back, so this cannot be refused: it can only be made loud. The checks before the first send make it
        // unreachable; if it ever happens a person reconciles it.
        $doctor = $this->payouts->doctorOf($payment->id);
        if ($doctor !== null && $this->payouts->balance($doctor, $refund->currency) < 0) {
            $refund->forceFill($refund->review('DOCTOR_PAYABLE_NEGATIVE'))->save();
            $this->audit->record('refunds.needs_review', 'refund', $refund->id, ['why' => 'DOCTOR_PAYABLE_NEGATIVE'], system: true);
            Log::critical('A refund drove a doctor balance below zero', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
            $this->notices->needsReview($refund->id);
        }
        $this->notices->refunded($payment);
    }

    /** Sets or clears the flags the facts call for: two or more returns, one of them not handled outside (D-10g), or no answer in time. The caller holds the locks. */
    private function review(Refund $refund): void
    {
        $all = $refund->returns_seen | $refund->returns_pending;
        if (($all & ($all - 1)) !== 0 && ($all & ~$refund->returns_handled) !== 0) {
            $this->flag($refund->id, Refund::RETURNED_TWICE);
        } elseif ($refund->review_reason === Refund::RETURNED_TWICE) {
            $refund->forceFill($this->reviewLeft($refund))->save();
            // A waiting request to handle it outside no longer applies, and must not block the next request.
            $this->withdraw($refund->id, [FinanceActions::HANDLED_OUTSIDE], 'The returns no longer add up to two.');
            $this->audit->record('refunds.review_cleared', 'refund', $refund->id, ['why' => Refund::RETURNED_TWICE, 'now' => $refund->review_reason], system: true);
        }
        if ($refund->status === 'PROCESSING' && $this->overdue($refund)) {
            $this->flag($refund->id, 'UNCONFIRMED');
        }
    }

    /**
     * The review columns once RETURNED_TWICE is cleared or handled: the reason that still holds without it, so that an older one is not lost.
     * (UNCONFIRMED comes back by itself: review() flags a refund past its deadline.) The caller holds the doctor's lock.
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

    /** Leaves the status as the truth we have and puts the refund on the reconciliation list, once. A second return overrides any reason. */
    private function flag(string $refundId, string $why): void
    {
        $query = Refund::query()->whereKey($refundId);
        match ($why) {
            Refund::RETURNED_TWICE => $query->where(fn ($q) => $q->whereNull('review_reason')->orWhere('review_reason', '<>', $why)),
            'DOCTOR_ALREADY_PAID' => $query->whereNull('needs_review_at'),
            // No answer: only an open refund waits for one, also if another worker settled it just now.
            default => $query->whereNull('needs_review_at')->where('status', 'PROCESSING'),
        };
        if ($query->update(['needs_review_at' => now(), 'review_reason' => $why]) === 0) {
            return;
        }
        $this->audit->record('refunds.needs_review', 'refund', $refundId, ['why' => $why], system: true);
        Log::critical('A refund needs manual reconciliation', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refundId, 'why' => $why]);
        $this->notices->needsReview($refundId);
    }
}
