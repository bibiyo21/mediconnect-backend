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
        if (Refund::query()->whereKey($refundId)->whereNotNull('returned_manually_at')->exists()) {
            $this->checkReturnedTwice($refundId);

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
                    $refund->forceFill(['needs_review_at' => null])->save();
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
        $attempt = $refund->send_attempt;
        $overdue = ($refund->resent_at ?? $refund->approved_at ?? $refund->created_at)->lte(CarbonImmutable::now()->subHours((int) config('payments.refund_review_after_hours')));
        try {
            // Never two returns: an earlier submission the provider now holds is followed instead of sending again.
            [$attempt, $answer] = $this->heldByProvider($refund, $payment, $refund->send_attempt - 1)
                ?? [$refund->send_attempt, $this->gateway->refundStatus((string) $payment->provider_payment_id, $refund->reference())
                    ?? $this->gateway->refundPayment((string) $payment->provider_payment_id, $refund->reference(), $refund->amount, $refund->currency)];
            if ($attempt !== $refund->send_attempt) {
                Refund::query()->whereKey($refund->id)->where('status', 'PROCESSING')->update(['send_attempt' => $attempt]);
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
        if ($answer->status === 'PENDING' && $overdue) {
            $this->flag($refund->id, 'UNCONFIRMED');
        }
    }

    /**
     * Before Finance sends a refused return again or records it as made another way (D-10f): if the provider holds one of the earlier
     * submissions after all (sent, or on its way), the refund follows that answer and true is returned.
     */
    public function adopt(string $refundId): bool
    {
        $refund = Refund::query()->findOrFail($refundId);
        if ($refund->status !== 'FAILED') {
            return false;
        }
        $held = $this->heldByProvider($refund, Payment::query()->findOrFail($refund->payment_id), $refund->send_attempt);
        if ($held === null) {
            return false;
        }
        [$attempt, $answer] = $held;
        DB::transaction(function () use ($refundId, $attempt, $answer) {
            $reopened = Refund::query()->whereKey($refundId)->where('status', 'FAILED')
                ->update(['status' => 'PROCESSING', 'send_attempt' => $attempt, 'needs_review_at' => null, 'updated_at' => now()]);
            if ($reopened === 1) {
                $this->audit->record('refunds.reopened', 'refund', $refundId, ['why' => 'PROVIDER_HAS_IT'], system: true);
                $this->apply($refundId, $answer, $attempt);
            }
        });

        return true;
    }

    /**
     * @param  int  $upTo  the last attempt to ask about
     * @return array{0: int, 1: GatewayRefund}|null the attempt the provider has sent, else one it is still sending
     */
    private function heldByProvider(Refund $refund, Payment $payment, int $upTo): ?array
    {
        $pending = null;
        for ($attempt = 1; $attempt <= $upTo; $attempt++) {
            $answer = $this->gateway->refundStatus((string) $payment->provider_payment_id, $refund->reference($attempt));
            if ($answer?->status === 'SUCCEEDED') {
                return [$attempt, $answer];
            }
            if ($answer?->status === 'PENDING') {
                $pending ??= [$attempt, $answer];
            }
        }

        return $pending;
    }

    /**
     * A return was recorded as made another way, yet the provider may still send its own. The books keep one return (one posting per
     * refund); a second one cannot be taken back from here, so it is put in front of a person.
     */
    private function checkReturnedTwice(string $refundId): void
    {
        $refund = Refund::query()->findOrFail($refundId);
        $payment = Payment::query()->findOrFail($refund->payment_id);
        if ($refund->needs_review_at !== null || $payment->provider !== $this->gateway->key()) {
            return;
        }
        Refund::query()->whereKey($refundId)->update(['updated_at' => now()]);
        if ($this->heldByProvider($refund, $payment, $refund->send_attempt) !== null) {
            $this->flag($refundId, 'RETURNED_TWICE');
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
            if ($refund->status !== 'PROCESSING' || $refund->send_attempt !== $attempt) {
                return;
            }
            // An answer without an id never erases the one we already have.
            $reference = $answer->providerRefundId ?? $refund->getAttribute('provider_refund_id');
            if ($answer->status === 'FAILED') {
                $refund->forceFill(['status' => 'FAILED', 'provider_refund_id' => $reference, 'needs_review_at' => CarbonImmutable::now()])->save();
                $this->audit->record('refunds.failed', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
                Log::critical('The gateway refused a refund', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
                $this->notices->refundFailed($payment);

                return;
            }
            if ($answer->status === 'PENDING') {
                if ($refund->getAttribute('provider_refund_id') === null && $answer->providerRefundId !== null) {
                    $refund->forceFill(['provider_refund_id' => $answer->providerRefundId])->save();
                    $this->audit->record('refunds.pending', 'refund', $refund->id, ['payment_id' => $payment->id], system: true);
                }

                return;
            }
            $refund->forceFill(['status' => 'SUCCEEDED', 'provider_refund_id' => $reference, 'needs_review_at' => null])->save();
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
                $refund->forceFill(['needs_review_at' => CarbonImmutable::now()])->save();
                $this->audit->record('refunds.needs_review', 'refund', $refund->id, ['why' => 'DOCTOR_PAYABLE_NEGATIVE'], system: true);
                Log::critical('A refund drove a doctor balance below zero', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refund->id]);
            }
            $this->audit->record('refunds.succeeded', 'refund', $refund->id, ['payment_id' => $payment->id, 'amount' => $refund->amount], system: true);
            $this->notices->refunded($payment);
        });
    }

    /** Leaves the status as the truth we have and puts the refund on the reconciliation list, once. */
    private function flag(string $refundId, string $why): void
    {
        if (Refund::query()->whereKey($refundId)->whereNull('needs_review_at')->update(['needs_review_at' => now()]) === 0) {
            return;
        }
        $this->audit->record('refunds.needs_review', 'refund', $refundId, ['why' => $why], system: true);
        Log::critical('A refund needs manual reconciliation', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refundId, 'why' => $why]);
    }
}
