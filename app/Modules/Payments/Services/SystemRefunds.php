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
        $overdue = ($refund->resent_at ?? $refund->approved_at ?? $refund->created_at)->lte(CarbonImmutable::now()->subHours((int) config('payments.refund_review_after_hours')));
        $attempt = $refund->followed();
        try {
            // Never two returns: every number used is asked about first, and one the provider holds is followed instead of sending.
            $held = $this->heldByProvider($refund, $payment);
            if ($held !== []) {
                [$attempt, $answer] = $this->follow($held);
            } else {
                $answer = $this->gateway->refundStatus((string) $payment->provider_payment_id, $refund->reference($attempt));
                // Only the newest number is ever submitted, and a flagged refund is only asked about.
                $answer ??= $attempt === $refund->send_attempt && $refund->needs_review_at === null
                    ? $this->gateway->refundPayment((string) $payment->provider_payment_id, $refund->reference($attempt), $refund->amount, $refund->currency)
                    : new GatewayRefund(null, 'PENDING');
            }
            if ($attempt !== $refund->followed()) {
                // Following another submission starts a new deadline.
                Refund::query()->whereKey($refund->id)->where('status', 'PROCESSING')->where('send_attempt', $refund->send_attempt)
                    ->update(['followed_attempt' => $attempt, 'resent_at' => now()]);
                $overdue = false;
            }
        } catch (Throwable $e) {
            if (! $overdue) {
                throw $e;
            }
            report($e);
            $this->flag($refund->id, 'UNCONFIRMED');

            return;
        }
        $this->apply($refund->id, $answer, $attempt);
        if (count($held) > 1) {
            $this->returnedTwice($refund->id, $held);
        } elseif ($answer->status === 'PENDING' && $overdue) {
            $this->flag($refund->id, 'UNCONFIRMED');
        }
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
        $held = $this->heldByProvider($refund, Payment::query()->findOrFail($refund->payment_id));
        if ($held === []) {
            return false;
        }
        $this->reopen($refund, $held);

        return true;
    }

    /** @param non-empty-array<int, GatewayRefund> $held */
    private function reopen(Refund $refund, array $held): void
    {
        [$attempt, $answer] = $this->follow($held);
        DB::transaction(function () use ($refund, $attempt, $answer) {
            $reopened = Refund::query()->whereKey($refund->id)->where('status', 'FAILED')->update([
                'status' => 'PROCESSING', 'followed_attempt' => $attempt, 'resent_at' => now(), 'watch_until' => now()->addDays(Refund::WATCH_DAYS),
                'updated_at' => now(), ...$refund->review(null),
            ]);
            if ($reopened === 1) {
                $this->audit->record('refunds.reopened', 'refund', $refund->id, ['why' => 'PROVIDER_HAS_IT'], system: true);
                $this->apply($refund->id, $answer, $attempt);
            }
        });
        if (count($held) > 1) {
            $this->returnedTwice($refund->id, $held);
        }
    }

    /** D-10g: asks the provider what it holds, so that a request and its approval count every return known now. */
    public function recordReturns(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        $this->returnedTwice($refundId, $this->heldByProvider($refund, Payment::query()->findOrFail($refund->payment_id)));
    }

    /**
     * Remembers every return known, and flags the refund when there are two or more and one of them was not handled outside (D-10g).
     *
     * @param  array<int, GatewayRefund>  $held
     */
    private function returnedTwice(string $refundId, array $held): void
    {
        $new = DB::transaction(function () use ($refundId, $held) {
            $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
            $seen = $refund->returns_seen | ($refund->returned_manually_at !== null ? 1 : 0);
            foreach (array_keys($held) as $attempt) {
                $seen |= 1 << $attempt;
            }
            if (($seen & ($seen - 1)) === 0) {
                return false; // fewer than two
            }
            $refund->forceFill(['returns_seen' => $seen])->save();

            return ($seen & ~$refund->returns_handled) !== 0;
        });
        if ($new) {
            $this->flag($refundId, Refund::RETURNED_TWICE);
        }
    }

    /** @return array<int, GatewayRefund> by number, every submission ever used that the provider has sent or is still sending */
    private function heldByProvider(Refund $refund, Payment $payment): array
    {
        $held = [];
        for ($attempt = 1; $attempt <= $refund->send_attempt; $attempt++) {
            $answer = $this->gateway->refundStatus((string) $payment->provider_payment_id, $refund->reference($attempt));
            if ($answer !== null && $answer->status !== 'FAILED') {
                $held[$attempt] = $answer;
            }
        }

        return $held;
    }

    /**
     * @param  non-empty-array<int, GatewayRefund>  $held
     * @return array{0: int, 1: GatewayRefund} one the provider has sent, else one it is still sending
     */
    private function follow(array $held): array
    {
        foreach ($held as $attempt => $answer) {
            if ($answer->status === 'SUCCEEDED') {
                return [$attempt, $answer];
            }
        }

        return [array_key_first($held), reset($held)];
    }

    /**
     * A settled refund that could still go back twice: sent more than once, or recorded as made another way. The books keep one return
     * (one posting per refund); a second one cannot be taken back from here, so it is put in front of a person.
     */
    private function watch(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        $payment = Payment::query()->findOrFail($refund->payment_id);
        $manual = $refund->returned_manually_at !== null;
        if ($refund->review_reason === Refund::RETURNED_TWICE || (! $manual && $refund->send_attempt === 1) || $payment->provider !== $this->gateway->key()) {
            return;
        }
        Refund::query()->whereKey($refundId)->update(['updated_at' => now()]);
        $held = $this->heldByProvider($refund, $payment);
        if (count($held) + ($manual ? 1 : 0) > 1) {
            $this->returnedTwice($refundId, $held);
        } elseif ($held !== [] && $refund->status === 'FAILED' && $refund->handled_outside_at === null) {
            $this->reopen($refund, $held);
        }
    }

    private function apply(string $refundId, GatewayRefund $answer, int $attempt): void
    {
        DB::transaction(function () use ($refundId, $answer, $attempt) {
            $paymentId = (string) Refund::query()->whereKey($refundId)->value('payment_id');
            $doctor = $this->payouts->doctorOf($paymentId);
            if ($doctor !== null) {
                $this->payouts->lockDoctor($doctor); // doctor, then payment, then refund: the order of every refund path
            }
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
            // An answer about an earlier submission says nothing about the one now on its way.
            if ($refund->status !== 'PROCESSING' || $refund->followed() !== $attempt) {
                return;
            }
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
        });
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
