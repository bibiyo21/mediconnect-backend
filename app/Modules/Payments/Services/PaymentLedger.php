<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Double-entry postings of captured and returned money. Rows are append-only; PostgreSQL refuses an unbalanced posting at commit and a
 * second capture of a payment. The platform's commission moves out of the doctor's payable in its own posting (and back, in proportion,
 * when money is refunded). Gateway fees are posted separately later.
 */
final class PaymentLedger
{
    public function __construct(private readonly CommissionRules $commissions) {}

    /** Usable money is owed to the doctor (before commission); money that cannot be used is owed back to the patient. */
    public function capture(Payment $payment, ?string $doctorProfileId): void
    {
        $this->post('PAYMENT_CAPTURE', $payment->id, null, $payment->amount, $payment->currency, (string) $payment->provider_payment_id, [
            ['GATEWAY_CLEARING', 'D', null, null],
            $doctorProfileId !== null ? ['DOCTOR_PAYABLE', 'C', 'DOCTOR', $doctorProfileId] : ['REFUND_PAYABLE', 'C', null, null],
        ]);
    }

    /** Money that was taken but cannot be matched to the payment (wrong amount or currency): held in suspense until Finance settles it. */
    public function suspense(Payment $payment, int $amount, string $currency): void
    {
        $this->post('ADJUSTMENT', $payment->id, null, $amount, $currency, (string) $payment->provider_payment_id, [
            ['GATEWAY_CLEARING', 'D', null, null],
            ['ADJUSTMENT', 'C', null, null],
        ]);
    }

    /** Finance approved returning money held in suspense: it becomes owed to the payer, so the refund posting clears it (D-10d). */
    public function releaseSuspense(Refund $refund, string $providerPaymentId): void
    {
        $this->post('ADJUSTMENT', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $providerPaymentId, [
            ['ADJUSTMENT', 'D', null, null],
            ['REFUND_PAYABLE', 'C', null, null],
        ]);
    }

    /** What is held in suspense for this payment in this currency. */
    public function heldInSuspense(string $paymentId, string $currency): int
    {
        return (int) DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')
            ->where('t.payment_id', $paymentId)->where('l.account_type', 'ADJUSTMENT')->where('l.currency', $currency)
            ->sum(DB::raw("CASE WHEN l.direction = 'C' THEN l.amount ELSE -l.amount END"));
    }

    /** The platform's share of a capture, moved out of the doctor's payable. Nothing is posted for a zero commission (the snapshot still records the rule). */
    public function commission(Payment $payment, string $doctorProfileId, int $commission): void
    {
        if ($commission <= 0) {
            return;
        }
        $this->post('COMMISSION', $payment->id, null, $commission, $payment->currency, (string) $payment->provider_payment_id, [
            ['DOCTOR_PAYABLE', 'D', 'DOCTOR', $doctorProfileId],
            ['PLATFORM_COMMISSION', 'C', 'PLATFORM', null],
        ]);
    }

    /** A cancelled booking's money stops being the doctor's and is owed to the payer, so the refund posting that follows clears it. */
    public function releaseDoctorShare(Refund $refund, string $providerRefundId): void
    {
        $doctor = DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')
            ->where('t.payment_id', $refund->payment_id)->where('t.transaction_type', 'PAYMENT_CAPTURE')->where('l.account_type', 'DOCTOR_PAYABLE')
            ->value('l.account_owner_id');
        if ($doctor === null) {
            return;
        }
        $this->reverseCommission($refund, $providerRefundId, (string) $doctor);
        $this->post('ADJUSTMENT', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $providerRefundId, [
            ['DOCTOR_PAYABLE', 'D', 'DOCTOR', (string) $doctor],
            ['REFUND_PAYABLE', 'C', null, null],
        ]);
    }

    /** The refunded share of the commission goes back to the doctor's payable first, so the release that follows takes the whole refund from one place. */
    private function reverseCommission(Refund $refund, string $providerRefundId, string $doctor): void
    {
        $amount = $this->commissions->reversalFor($refund->payment_id, $refund->id, $refund->amount);
        if ($amount <= 0) {
            return;
        }
        $original = DB::table('payment_transactions')->where('payment_id', $refund->payment_id)->where('transaction_type', 'COMMISSION')->value('id');
        $this->post('REVERSAL', $refund->payment_id, $refund->id, $amount, $refund->currency, $providerRefundId, [
            ['PLATFORM_COMMISSION', 'D', 'PLATFORM', null],
            ['DOCTOR_PAYABLE', 'C', 'DOCTOR', $doctor],
        ], $original === null ? null : (string) $original);
    }

    public function refund(Refund $refund, string $providerRefundId): void
    {
        $this->post('REFUND', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $providerRefundId, [
            ['REFUND_PAYABLE', 'D', null, null],
            ['GATEWAY_CLEARING', 'C', null, null],
        ]);
    }

    /** Finance returned it outside the provider (D-10f): the one REFUND posting of this refund, so the provider cannot be counted too. */
    public function manualReturn(Refund $refund, string $actionId): void
    {
        $this->post('REFUND', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $actionId, [
            ['REFUND_PAYABLE', 'D', null, null],
            ['MANUAL_RETURN_CLEARING', 'C', null, null],
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: string|null, 3: string|null}> $lines account, direction, owner type, owner id */
    private function post(string $type, string $paymentId, ?string $refundId, int $amount, string $currency, string $reference, array $lines, ?string $reverses = null): void
    {
        $id = (string) Str::uuid7();
        $at = now();
        DB::table('payment_transactions')->insert([
            'id' => $id, 'transaction_type' => $type, 'payment_id' => $paymentId, 'refund_id' => $refundId,
            'reverses_transaction_id' => $reverses, 'amount' => $amount, 'currency' => $currency, 'provider_reference' => $reference, 'occurred_at' => $at,
        ]);
        DB::table('financial_ledger')->insert(array_map(fn (array $line) => [
            'payment_transaction_id' => $id, 'account_type' => $line[0], 'direction' => $line[1], 'account_owner_type' => $line[2],
            'account_owner_id' => $line[3], 'amount' => $amount, 'currency' => $currency, 'entry_at' => $at,
        ], $lines));
    }
}
