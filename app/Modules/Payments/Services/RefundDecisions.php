<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Exceptions\RefundNotDecidable;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Maker-checker on cancellation refunds and on money set aside for Finance (D-10d: a wrong amount or a second charge, always returned in full). The decision is made under the payment and refund locks (the order RefundSender uses), so of two
 * decisions at once exactly one applies. Approval only records and queues; the money is sent after commit, so everything the books
 * need is checked and written here, before the provider is asked. Nothing says Finance may keep set-aside money, so rejecting it only
 * records why and leaves it queued and flagged.
 */
final class RefundDecisions
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PayableAppointments $appointments,
        private readonly PaymentNotices $notices,
        private readonly RecordsAudit $audit,
        private readonly PayoutCoverage $payouts,
        private readonly PaymentLedger $ledger,
    ) {}

    public function approve(string $refundId, User $staff, string $note): Refund
    {
        $this->gateway->assertAvailable();

        try {
            return $this->approveRefund($refundId, $staff, $note);
        } catch (RefundNotDecidable $e) {
            // The refusal rolled back everything, so the trail is written here: the refund stays REQUESTED and goes on the reconciliation list.
            if ($e->reasonCode() === PayoutCoverage::REASON) {
                $this->flagDoctorAlreadyPaid($refundId, $staff);
            }
            throw $e;
        }
    }

    private function approveRefund(string $refundId, User $staff, string $note): Refund
    {
        return $this->decide($refundId, $staff, function (Refund $refund, Payment $payment) use ($staff, $note) {
            // A wrong amount was never captured: what may go back is what sits in suspense, which may be more than the price.
            $mismatch = $refund->getAttribute('reason_note') === Payment::AMOUNT_MISMATCH;
            $refundable = $mismatch
                ? $payment->getAttribute('failure_code') === Payment::AMOUNT_MISMATCH && $refund->amount === $this->ledger->heldInSuspense($payment->id, $refund->currency)
                : $payment->status === PaymentStatus::Paid && $refund->amount <= $payment->amount - $payment->refunded_amount;
            if ($payment->provider !== $this->gateway->key() || ! $refundable) {
                throw new RefundNotDecidable('payment_not_refundable', 'The payment can no longer be refunded here.');
            }
            if ($this->payouts->refusal($payment->id, $refund) !== null) {
                throw new RefundNotDecidable(PayoutCoverage::REASON, 'The doctor may already have been paid this money. It cannot be refunded here; Finance handles it by hand.');
            }
            $refund->forceFill(['status' => 'APPROVED', 'approved_by' => $staff->id, 'approved_at' => CarbonImmutable::now(), 'decision_note' => $note, ...$refund->review(null)])->save();
            if ($mismatch) {
                $this->ledger->releaseSuspense($refund, (string) $payment->provider_payment_id);
            }
            $this->audit->record('refunds.approved', 'refund', $refund->id, ['payment_id' => $payment->id, 'amount' => $refund->amount, 'reason' => $note]);
            $this->notices->refundApproved($payment);
            DB::afterCommit(function () use ($refund) {
                ProcessRefund::dispatchOrReport($refund->id);
            });
        });
    }

    private function flagDoctorAlreadyPaid(string $refundId, User $staff): void
    {
        $paymentId = Refund::query()->whereKey($refundId)->value('payment_id');
        if (Refund::query()->whereKey($refundId)->whereNull('needs_review_at')->update(['needs_review_at' => now(), 'review_reason' => 'DOCTOR_ALREADY_PAID']) > 0) {
            $this->audit->record('refunds.blocked', 'refund', $refundId, ['payment_id' => $paymentId, 'why' => 'DOCTOR_ALREADY_PAID', 'decided_by' => $staff->id]);
            Log::warning('A refund was not approved: the doctor may already be paid', ['metric' => 'PAYMENT_FAILURES', 'refund_id' => $refundId, 'payment_id' => $paymentId]);
        }
    }

    public function reject(string $refundId, User $staff, string $note): Refund
    {
        return $this->decide($refundId, $staff, function (Refund $refund, Payment $payment) use ($staff, $note) {
            if ($refund->setAside()) {
                // The first note stays; every one is in the audit log.
                $refund->forceFill(['decision_note' => $refund->decision_note ?? $note, ...$refund->review('REJECTION_RECORDED')])->save();
                $this->audit->record('refunds.rejection_recorded', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => $note]);

                return;
            }
            $refund->forceFill(['status' => 'REJECTED', 'rejected_by' => $staff->id, 'rejected_at' => CarbonImmutable::now(), 'decision_note' => $note])->save();
            $this->audit->record('refunds.rejected', 'refund', $refund->id, ['payment_id' => $payment->id, 'reason' => $note]);
            $this->notices->refundRejected($payment);
        });
    }

    /**
     * The requester made the cancellation; the payer and the patient's accounts receive the money; the doctor and the clinic keep it if
     * the refund is rejected; whoever made the booking has a part in it even after they stop acting for the patient. None of them may decide.
     */
    public function conflicted(Refund $refund, Payment $payment, User $staff): bool
    {
        return $this->ownMoney($refund, $payment, $staff)
            || in_array($staff->id, $this->appointments->patientUserIds($payment->payable_id), true)
            || $this->appointments->isProvider($staff, $payment->payable_id)
            || $this->appointments->bookedBy($payment->payable_id) === $staff->id;
    }

    /**
     * conflicted() for a page, in a few queries: which buttons the list shows. A decision still asks conflicted() under its locks.
     *
     * @param  list<array{Refund, Payment}>  $rows
     * @return array<string, bool> by refund id
     */
    public function conflictedEach(array $rows, User $staff): array
    {
        $involved = array_flip($this->appointments->involving($staff, array_map(fn (array $row) => $row[1]->payable_id, $rows)));
        $conflicted = [];
        foreach ($rows as [$refund, $payment]) {
            $conflicted[$refund->id] = $this->ownMoney($refund, $payment, $staff) || isset($involved[$payment->payable_id]);
        }

        return $conflicted;
    }

    private function ownMoney(Refund $refund, Payment $payment, User $staff): bool
    {
        return in_array($staff->id, [$refund->requested_by, $payment->payer_user_id], true);
    }

    /** @param callable(Refund, Payment): void $apply */
    private function decide(string $refundId, User $staff, callable $apply): Refund
    {
        $paymentId = Refund::query()->whereKey($refundId)->value('payment_id');
        abort_if($paymentId === null, 404, 'Refund not found.');

        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($refundId, $paymentId, $staff, $apply) {
                // Doctor row first (the lock payouts take), then payment, then refund: the order of every refund path.
                $doctor = $this->payouts->doctorOf((string) $paymentId);
                if ($doctor !== null) {
                    $this->payouts->lockDoctor($doctor);
                }
                $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
                $refund = Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail();
                if (! $refund->decidable()) {
                    throw new RefundNotDecidable('manual_only', 'This refund is handled manually and cannot be decided here.');
                }
                abort_if($this->conflicted($refund, $payment, $staff), 403, 'Someone else must decide this refund: you are part of the cancellation, the appointment or the money.');
                if ($refund->status !== 'REQUESTED') {
                    throw new RefundNotDecidable('already_decided', 'This refund was already decided.');
                }
                $apply($refund, $payment);

                return $refund;
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }
    }
}
