<?php

namespace App\Modules\Payments\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The commission a clinic owes on money it took itself (7C, financial-ledger.md). The patient's money is never posted: the platform did not
 * hold it. These postings never touch DOCTOR_PAYABLE, so no payout changes. What a clinic owes is derived from COMMISSION_RECEIVABLE.
 */
final class ClinicCommissionLedger
{
    public function charge(string $clinicPaymentId, string $clinicId, int $commission, string $currency): void
    {
        if ($commission <= 0) {
            return;
        }
        $this->post('COMMISSION', $clinicPaymentId, $commission, $currency, null, [
            ['COMMISSION_RECEIVABLE', 'D', 'CLINIC', $clinicId],
            ['PLATFORM_COMMISSION', 'C', 'PLATFORM', null],
        ]);
    }

    /** Takes back the whole commission of a voided record; nothing to do when none was posted. */
    public function reverse(string $clinicPaymentId, string $clinicId): void
    {
        $posted = DB::table('payment_transactions')->where('clinic_payment_id', $clinicPaymentId)->where('transaction_type', 'COMMISSION')->first(['id', 'amount', 'currency']);
        if ($posted === null) {
            return;
        }
        $this->post('REVERSAL', $clinicPaymentId, (int) $posted->amount, $posted->currency, $posted->id, [
            ['PLATFORM_COMMISSION', 'D', 'PLATFORM', null],
            ['COMMISSION_RECEIVABLE', 'C', 'CLINIC', $clinicId],
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string|null}> $lines account, direction, owner type, owner id */
    private function post(string $type, string $clinicPaymentId, int $amount, string $currency, ?string $reverses, array $lines): void
    {
        $id = (string) Str::uuid7();
        $at = now();
        DB::table('payment_transactions')->insert([
            'id' => $id, 'transaction_type' => $type, 'clinic_payment_id' => $clinicPaymentId, 'reverses_transaction_id' => $reverses,
            'amount' => $amount, 'currency' => $currency, 'occurred_at' => $at,
        ]);
        DB::table('financial_ledger')->insert(array_map(fn (array $line) => [
            'payment_transaction_id' => $id, 'account_type' => $line[0], 'direction' => $line[1], 'account_owner_type' => $line[2],
            'account_owner_id' => $line[3], 'amount' => $amount, 'currency' => $currency, 'entry_at' => $at,
        ], $lines));
    }
}
