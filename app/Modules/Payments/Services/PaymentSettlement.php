<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\PaidOutcome;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Jobs\VerifyPayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only place a payment learns it was paid or failed: the webhook job, the status poll and reconciliation all come here. The gateway
 * is asked outside any transaction; its answer is applied under locks (hold, appointment, payment, slot), so running it twice, at once
 * or after a crash changes nothing the second time. Everything it writes is attributed to the system, never to a signed-in user.
 */
final class PaymentSettlement
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PayableAppointments $appointments,
        private readonly PaymentLedger $ledger,
        private readonly CommissionRules $commissions,
        private readonly PaymentNotices $notices,
        private readonly RecordsAudit $audit,
    ) {}

    /** @throws PaymentBusy on a lock wait or deadlock: try again */
    public function sync(string $paymentId, ConfirmedVia $via): void
    {
        $this->settle($paymentId, $via);
    }

    /**
     * The payer's cancel: like sync(), but first asks the gateway to close a payment that is still unpaid.
     *
     * @param  bool  $markedNow  whether this cancel set the payment's cancel mark; false when an earlier one had
     *
     * @throws PaymentBusy
     */
    public function cancel(string $paymentId, ConfirmedVia $via, bool $markedNow): void
    {
        $this->settle($paymentId, $via, $markedNow);
    }

    /** @param bool|null $payerCancel null when nobody asked to cancel; otherwise cancel()'s $markedNow */
    private function settle(string $paymentId, ConfirmedVia $via, ?bool $payerCancel = null): void
    {
        $payment = Payment::query()->find($paymentId);
        if ($payment === null || $payment->status->isCaptured() || $payment->provider !== $this->gateway->key()) {
            return;
        }
        if ($payment->getAttribute('failure_code') === Payment::AMOUNT_MISMATCH) {
            $this->recordLateAmount($payment->id);

            return;
        }
        $answer = $payment->provider_payment_id !== null
            ? $this->gateway->verifyPayment($payment->provider_payment_id)
            : $this->gateway->getPaymentStatus($payment->id);
        // A booking that was cancelled, was paid another way or has money under review must not stay payable. EXPIRED is left: a late payment may revive it (D-10).
        if ($answer !== null && in_array($answer->status->value, PaymentStatus::open(), true) && in_array($payment->status->value, PaymentStatus::open(), true)
            && ($payerCancel !== null || Payment::underReview($payment->payable_id) || ! in_array($this->appointments->status($payment->payable_id), [AppointmentStatus::PendingPayment, AppointmentStatus::Expired], true))) {
            $answer = $this->gateway->cancelPayment($answer->providerPaymentId) ?? $answer;
        }

        try {
            LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->apply($payment->id, $payment->payable_id, $answer, $via, $payerCancel));
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }
    }

    /**
     * D-10e: an entry without a usable amount (open or closed) for which the provider now reports money becomes an ordinary wrong
     * amount, so Finance returns it (D-10d). Money that was received is never closed. Nothing else about a set-aside payment changes.
     *
     * @return bool whether money was recorded now
     *
     * @throws PaymentBusy
     */
    public function recordLateAmount(string $paymentId): bool
    {
        $payment = Payment::query()->find($paymentId);
        $zero = fn () => Refund::query()->where('payment_id', $paymentId)->where('reason_code', 'SERVICE_ISSUE')
            ->where('reason_note', Payment::AMOUNT_MISMATCH)->where('amount', 0);
        if ($payment === null || $payment->provider_payment_id === null || $payment->provider !== $this->gateway->key() || ! $zero()->exists()) {
            return false;
        }
        $answer = $this->gateway->verifyPayment($payment->provider_payment_id);
        // Reconciliation asks again no sooner than an hour from now, and other payments get their turn.
        Payment::query()->whereKey($paymentId)->update(['last_verified_at' => now()]);
        // No answer says nothing; returned at the provider is not taken back. Any other answer that is not paid names no money (review 6P-9 m-3).
        if ($answer === null || in_array($answer->status, [PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true)) {
            return false;
        }
        $paid = $answer->status === PaymentStatus::Paid;
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($payment, $answer, $paid, $zero) {
                // D-10g: an entry handled outside is never booked or returned from here. Judged on the locked row (review 6P-8 m-1), so an
                // approval that commits while the provider is being asked wins.
                if (! $paid || ! $answer->hasUsableMoney() || $zero()->whereNotNull('handled_outside_at')->exists()) {
                    $refund = $zero()->lockForUpdate()->first();
                    if ($refund !== null) {
                        $this->noteReported($refund, $paid ? $answer : null);
                    }

                    return false;
                }
                $this->appointments->lock($payment->payable_id);
                $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $refund = $zero()->lockForUpdate()->first();
                if ($refund === null) {
                    return false;
                }
                if ($refund->handled_outside_at !== null) {
                    $this->noteReported($refund, $answer);

                    return false;
                }
                $this->ledger->suspense($locked, $answer->amount, $answer->currency);
                $refund->forceFill(['status' => 'REQUESTED', 'amount' => $answer->amount, 'currency' => $answer->currency,
                    'approved_by' => null, 'approved_at' => null, ...$refund->review(null)])->save();
                DB::table('refund_actions')->where('refund_id', $refund->id)->where('status', 'PENDING')
                    ->update(['status' => 'REJECTED', 'decided_at' => now(), 'decision_note' => 'The provider reported an amount.', 'updated_at' => now()]);
                $this->audit->record('refunds.amount_received', 'refund', $refund->id, ['payment_id' => $locked->id, 'amount' => $answer->amount], system: true);
                $this->notices->underReview($locked);

                return true;
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }
    }

    private function apply(string $paymentId, string $appointmentId, ?GatewayPayment $answer, ConfirmedVia $via, ?bool $payerCancel): void
    {
        $appointment = $this->appointments->lock($appointmentId);
        $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
        if ($appointment === null || $payment->status->isCaptured() || $payment->getAttribute('failure_code') === Payment::AMOUNT_MISMATCH) {
            return;
        }
        $payment->forceFill(['last_verified_at' => CarbonImmutable::now()]);
        if ($answer !== null && $payment->provider_payment_id === null) {
            $payment->forceFill(['provider_payment_id' => $answer->providerPaymentId]);
        }
        $open = in_array($payment->status->value, PaymentStatus::open(), true);
        if ($payerCancel !== null && $answer !== null) {
            $this->noteCancelAnswer($payment, $answer->status, $open, $payerCancel);
        }

        if ($answer === null) {
            // The gateway never heard of it: after its expiry nobody can pay it any more. One it once accepted gets a day longer.
            $deadline = $payment->status === PaymentStatus::Initiated ? CarbonImmutable::now() : CarbonImmutable::now()->subDay();
            if ($open && $payment->expires_at->lte($deadline)) {
                $this->move($payment, PaymentStatus::Expired, $via);
            } else {
                $payment->save();
            }
        } elseif ($answer->status === PaymentStatus::Paid) {
            $this->capture($payment, $appointment, $answer, $via);
        } elseif ($open && $answer->status !== $payment->status) {
            $this->move($payment, $answer->status, $via);
        } else {
            $payment->save();
        }
    }

    /**
     * What the gateway's answer to a payer cancel says about the cancel mark, under the lock (D-10c). Closed: given up, also when an
     * overlapping refused cancel had cleared the mark. Still payable: the provider refused, so not given up. Already paid: refused
     * too, unless an earlier cancel is still unanswered, whose money goes back.
     */
    private function noteCancelAnswer(Payment $payment, PaymentStatus $answer, bool $open, bool $markedNow): void
    {
        if (in_array($answer, [PaymentStatus::Failed, PaymentStatus::Expired, PaymentStatus::Cancelled], true)) {
            $payment->forceFill(['payer_cancel_requested_at' => $payment->payer_cancel_requested_at ?? CarbonImmutable::now()]);
        } elseif ($open && ($answer !== PaymentStatus::Paid || $markedNow)) {
            $payment->forceFill(['payer_cancel_requested_at' => null]);
        }
    }

    private function move(Payment $payment, PaymentStatus $to, ConfirmedVia $via): void
    {
        $from = $payment->status;
        $payment->forceFill(['status' => $to, 'version' => $payment->version + 1])->save();
        $this->audit->record('payments.status_changed', 'payment', $payment->id, ['from' => $from->value, 'to' => $to->value, 'via' => $via->value], system: true);
        if ($to === PaymentStatus::Failed) {
            Log::info('Payment failed', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);
            $this->notices->failed($payment);
        }
    }

    private function capture(Payment $payment, PayableAppointment $appointment, GatewayPayment $answer, ConfirmedVia $via): void
    {
        if ($answer->amount !== $payment->amount || $answer->currency !== $payment->currency) {
            $this->setAsideMismatch($payment, $answer, $via);

            return;
        }
        // Another payment of this booking already took usable money. The refund it got when the booking ended does not change that, sent or
        // not (D-10a).
        $duplicate = Payment::query()->where('payable_type', $payment->payable_type)->where('payable_id', $payment->payable_id)
            ->whereKeyNot($payment->id)->whereNotNull('paid_at')
            ->whereNotExists(fn ($q) => $q->from('refunds')->whereColumn('refunds.payment_id', 'payments.id')->whereNotIn('reason_code', Refund::BOOKING_ENDED_REASONS))->exists();
        // D-10c: a payment its payer cancelled never confirms a booking. Read before the status changes. A second charge is Finance's (D-10d).
        $outcome = match (true) {
            $duplicate => PaidOutcome::AlreadyConfirmed,
            $payment->givenUpByPayer() => null,
            default => $this->appointments->confirmPaid($payment->payable_id),
        };

        $from = $payment->status;
        $payment->forceFill(['status' => PaymentStatus::Paid, 'paid_at' => CarbonImmutable::now(), 'confirmed_via' => $via->value, 'failure_code' => null, 'version' => $payment->version + 1])->save();
        // Money of a booking that is confirmed, or waits for the clinic with it, is the doctor's until it is returned.
        $keeps = $outcome === PaidOutcome::Confirmed || $outcome === PaidOutcome::AwaitingApproval;
        $this->ledger->capture($payment, $keeps ? $appointment->doctorProfileId : null);
        if ($keeps) {
            // Only usable money earns commission; money that is going straight back to the payer owes none.
            $this->ledger->commission($payment, $appointment->doctorProfileId, $this->commissions->snapshot($payment, $appointment));
        }
        $this->audit->record('payments.captured', 'payment', $payment->id,
            ['from' => $from->value, 'via' => $via->value, 'amount' => $payment->amount, 'currency' => $payment->currency, 'outcome' => $outcome->value ?? 'CANCELLED_BY_PAYER'], system: true);

        if ($outcome === null) {
            $this->returnInFull($payment, 'PAYMENT_CANCELLED_BY_PAYER');
        } elseif ($outcome === PaidOutcome::SlotLost) {
            $this->returnInFull($payment, 'LATE_PAYMENT_SLOT_LOST');
        } elseif ($outcome === PaidOutcome::BookingCancelled) {
            $this->returnInFull($payment, 'CAPTURE_ON_CANCELLED_BOOKING');
        } elseif ($outcome === PaidOutcome::AlreadyConfirmed) {
            $this->setAsideExtraPayment($payment);
        } else {
            // Paid by this one (for example a payment given up and then completed): any other still-open one must not be paid too.
            $this->closeOthers($payment, $via);
        }
    }

    /** Asks for the booking's other open payments to be checked, and closed, after this transaction commits. */
    private function closeOthers(Payment $payment, ConfirmedVia $via): void
    {
        foreach (Payment::query()->where('payable_type', $payment->payable_type)->where('payable_id', $payment->payable_id)
            ->whereKeyNot($payment->id)->whereIn('status', PaymentStatus::open())->pluck('id') as $other) {
            VerifyPayment::dispatch((string) $other, $via);
        }
    }

    /**
     * Money of a different amount or currency (owner: no policy covers it, so Finance decides). Never confirmed, never refunded by itself:
     * the received amount is posted to suspense, a refund waits in Finance's queue, the patient is told and no new payment can start.
     * A "paid" answer with no usable amount or currency posts nothing and leaves Finance an entry of zero.
     */
    private function setAsideMismatch(Payment $payment, GatewayPayment $answer, ConfirmedVia $via): void
    {
        $from = $payment->status;
        $payment->forceFill(['status' => PaymentStatus::Failed, 'failure_code' => Payment::AMOUNT_MISMATCH, 'version' => $payment->version + 1])->save();
        $this->audit->record('payments.amount_mismatch', 'payment', $payment->id,
            ['from' => $from->value, 'via' => $via->value, 'received_amount' => $answer->amount, 'received_currency' => mb_substr($answer->currency, 0, 10)], system: true);
        if ($answer->hasUsableMoney()) {
            $this->ledger->suspense($payment, $answer->amount, $answer->currency);
            $this->openRefund($payment, 'SERVICE_ISSUE', 'REQUESTED', Payment::AMOUNT_MISMATCH, $answer->amount, $answer->currency);
        } else {
            $refund = $this->openRefund($payment, 'SERVICE_ISSUE', 'REQUESTED', Payment::AMOUNT_MISMATCH, 0);
            if ($answer->amount > 0) {
                $refund->forceFill($this->reported($answer))->save();
            }
        }
        $this->notices->underReview($payment);
        $this->closeOthers($payment, $via);
        Log::critical('Gateway amount differs from the payment', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);
    }

    /**
     * Keeps the amount the provider names now for an entry that is not booked from it, or that it names none any more, and tells Finance when
     * that entry was already handled outside (D-10g) or closed (review 6P-8 m-2). The caller holds the refund's lock.
     */
    private function noteReported(Refund $refund, ?GatewayPayment $answer): void
    {
        $reported = $answer !== null && $answer->amount > 0 ? $this->reported($answer) : ['reported_amount' => null, 'reported_currency' => null];
        // An older version could leave the flag although the handled amount is named again: that one is looked at once more (review 6P-11 n-1).
        if ($refund->reported_amount === $reported['reported_amount'] && $refund->reported_currency === $reported['reported_currency']
            && ! ($refund->review_reason === Refund::REPORTED_AFTER_HANDLED && $this->asHandled($refund, $reported))) {
            return;
        }
        $why = match (true) {
            $refund->handled_outside_at !== null => $this->asHandled($refund, $reported) ? null : Refund::REPORTED_AFTER_HANDLED,
            $refund->status === 'CLOSED' && $reported['reported_amount'] !== null => Refund::REPORTED_AFTER_CLOSE,
            default => null,
        };
        $cleared = $why === null && in_array($refund->review_reason, [Refund::REPORTED_AFTER_CLOSE, Refund::REPORTED_AFTER_HANDLED], true);
        $refund->forceFill($reported + ($why === null && ! $cleared ? [] : $refund->review($why)))->save();
        if ($cleared) {
            // Nothing is left to handle, so a request to do so must not stay open (review 6P-10 n-2).
            DB::table('refund_actions')->where('refund_id', $refund->id)->where('action', FinanceActions::HANDLED_OUTSIDE)->where('status', 'PENDING')
                ->update(['status' => 'REJECTED', 'decided_at' => now(), 'updated_at' => now(),
                    'decision_note' => $reported['reported_amount'] === null ? 'The provider no longer names an amount.' : 'The provider names the amount that was handled again.']);
            $this->audit->record('refunds.review_cleared', 'refund', $refund->id, $reported, system: true);
        }
        if ($reported['reported_amount'] === null) {
            $this->audit->record('refunds.reported_amount_withdrawn', 'refund', $refund->id, system: true);
        }
        if ($why !== null) {
            $this->audit->record('refunds.needs_review', 'refund', $refund->id, ['why' => $why] + $reported, system: true);
            $this->notices->needsReview($refund->id);
        }
    }

    /**
     * Whether an entry handled outside still agrees with the provider: the handled amount is named (again), or nothing is and nothing was
     * when it was handled. A flag that is already set is cleared only by the handled amount.
     *
     * @param  array{reported_amount: int|null, reported_currency: string|null}  $reported
     */
    private function asHandled(Refund $refund, array $reported): bool
    {
        if ($reported['reported_amount'] !== null) {
            return $reported['reported_amount'] === $refund->handled_amount && $reported['reported_currency'] === $refund->handled_currency;
        }

        return $refund->review_reason === null && DB::table('refund_actions')->where('refund_id', $refund->id)->where('action', FinanceActions::HANDLED_OUTSIDE)
            ->where('status', 'APPROVED')->orderByDesc('decided_at')->orderByDesc('id')->limit(1)->value('reported_amount') === null;
    }

    /** @return array{reported_amount: int, reported_currency: string} money the provider names but that cannot be booked, for Finance to see */
    private function reported(GatewayPayment $answer): array
    {
        return ['reported_amount' => $answer->amount, 'reported_currency' => mb_substr($answer->currency, 0, 10)];
    }

    /** D-10, D-10a and D-10c: no approval needed. The captured amount, system actor, sent after commit (and again by reconciliation). */
    private function returnInFull(Payment $payment, string $reason): void
    {
        $refund = $this->openRefund($payment, $reason, 'APPROVED');
        $reason === 'PAYMENT_CANCELLED_BY_PAYER' ? $this->notices->returningCancelled($payment) : $this->notices->returning($payment);
        DB::afterCommit(function () use ($refund) {
            ProcessRefund::dispatchOrReport($refund->id);
        });
    }

    /** A second payment for a booking that is already paid: not covered by the D-10 or D-10a exemptions, so it waits for finance approval. */
    private function setAsideExtraPayment(Payment $payment): void
    {
        $this->openRefund($payment, 'SERVICE_ISSUE', 'REQUESTED', 'DUPLICATE_PAYMENT');
        $this->notices->underReview($payment);
        Log::critical('A booking was paid twice; a refund is waiting for approval', ['metric' => 'PAYMENT_FAILURES', 'payment_id' => $payment->id]);
    }

    private function openRefund(Payment $payment, string $reason, string $status, ?string $note = null, ?int $amount = null, ?string $currency = null): Refund
    {
        $refund = new Refund;
        $refund->forceFill(['payment_id' => $payment->id, 'amount' => $amount ?? $payment->amount, 'currency' => $currency ?? $payment->currency,
            'reason_code' => $reason, 'reason_note' => $note, 'status' => $status])->save();
        $this->audit->record('refunds.created', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => $reason, 'status' => $status, 'amount' => $refund->amount], system: true);

        return $refund;
    }
}
