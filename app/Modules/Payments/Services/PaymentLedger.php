<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Double-entry postings of captured and returned money. Rows are append-only; PostgreSQL refuses an unbalanced posting at commit and a
 * second capture of a payment. Commission and gateway fees are posted separately later.
 */
final class PaymentLedger
{
    /** Usable money is owed to the doctor (before commission); money that cannot be used is owed back to the patient. */
    public function capture(Payment $payment, ?string $doctorProfileId): void
    {
        $this->post('PAYMENT_CAPTURE', $payment->id, null, $payment->amount, $payment->currency, (string) $payment->provider_payment_id, [
            ['GATEWAY_CLEARING', 'D', null, null],
            $doctorProfileId !== null ? ['DOCTOR_PAYABLE', 'C', 'DOCTOR', $doctorProfileId] : ['REFUND_PAYABLE', 'C', null, null],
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
        $this->post('ADJUSTMENT', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $providerRefundId, [
            ['DOCTOR_PAYABLE', 'D', 'DOCTOR', (string) $doctor],
            ['REFUND_PAYABLE', 'C', null, null],
        ]);
    }

    public function refund(Refund $refund, string $providerRefundId): void
    {
        $this->post('REFUND', $refund->payment_id, $refund->id, $refund->amount, $refund->currency, $providerRefundId, [
            ['REFUND_PAYABLE', 'D', null, null],
            ['GATEWAY_CLEARING', 'C', null, null],
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: string|null, 3: string|null}> $lines account, direction, owner type, owner id */
    private function post(string $type, string $paymentId, ?string $refundId, int $amount, string $currency, string $reference, array $lines): void
    {
        $id = (string) Str::uuid7();
        $at = now();
        DB::table('payment_transactions')->insert([
            'id' => $id, 'transaction_type' => $type, 'payment_id' => $paymentId, 'refund_id' => $refundId,
            'amount' => $amount, 'currency' => $currency, 'provider_reference' => $reference, 'occurred_at' => $at,
        ]);
        DB::table('financial_ledger')->insert(array_map(fn (array $line) => [
            'payment_transaction_id' => $id, 'account_type' => $line[0], 'direction' => $line[1], 'account_owner_type' => $line[2],
            'account_owner_id' => $line[3], 'amount' => $amount, 'currency' => $currency, 'entry_at' => $at,
        ], $lines));
    }
}
