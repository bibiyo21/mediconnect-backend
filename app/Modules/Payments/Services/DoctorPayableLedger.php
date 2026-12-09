<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\DoctorPayable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The doctor's side of the ledger for payouts. The balance is derived from `financial_ledger` and never stored. Each posting balances on
 * its own (PostgreSQL checks this at commit) and is unique per payout (partial unique indexes).
 */
final class DoctorPayableLedger implements DoctorPayable
{
    public function withdrawable(string $doctorProfileId, string $currency, CarbonImmutable $completedBefore): int
    {
        // One statement = one snapshot: the earned total, the open refunds and the reserved total always agree with each other.
        $row = DB::selectOne(<<<'SQL'
            WITH doctor_lines AS (
                SELECT t.payment_id, l.amount * CASE WHEN l.direction = 'C' THEN 1 ELSE -1 END AS signed
                FROM financial_ledger l
                JOIN payment_transactions t ON t.id = l.payment_transaction_id
                WHERE l.account_type = 'DOCTOR_PAYABLE' AND l.account_owner_type = 'DOCTOR' AND l.account_owner_id = ? AND l.currency = ?
            ), earned AS (
                SELECT payment_id, SUM(signed) AS net FROM doctor_lines WHERE payment_id IS NOT NULL GROUP BY payment_id
            ), eligible AS (
                SELECT e.net
                FROM earned e
                JOIN payments p ON p.id = e.payment_id AND p.payable_type = 'APPOINTMENT'
                JOIN appointments a ON a.id = p.payable_id AND a.status = 'COMPLETED'
                WHERE EXISTS (SELECT 1 FROM appointment_status_history h WHERE h.appointment_id = a.id AND h.to_status = 'COMPLETED' AND h.occurred_at <= ?)
                  AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id AND r.status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED'))
            )
            SELECT COALESCE((SELECT SUM(net) FROM eligible), 0)::bigint AS eligible,
                   COALESCE((SELECT -SUM(signed) FROM doctor_lines WHERE payment_id IS NULL), 0)::bigint AS reserved,
                   COALESCE((SELECT SUM(signed) FROM doctor_lines), 0)::bigint AS balance
        SQL, [$doctorProfileId, $currency, $completedBefore->utc()->format('Y-m-d H:i:s.uP')]);

        return max(0, min((int) $row->eligible - (int) $row->reserved, (int) $row->balance));
    }

    public function reserve(string $payoutId, string $doctorProfileId, int $amount, string $currency): string
    {
        return $this->post('PAYOUT', $payoutId, $amount, $currency, null, null, [
            ['DOCTOR_PAYABLE', 'D', 'DOCTOR', $doctorProfileId],
            ['PAYOUT_CLEARING', 'C', 'DOCTOR', $doctorProfileId],
        ]);
    }

    public function settle(string $payoutId, string $doctorProfileId, int $amount, string $currency, string $bankReference): void
    {
        $this->post('PAYOUT_SETTLEMENT', $payoutId, $amount, $currency, $bankReference, null, [
            ['PAYOUT_CLEARING', 'D', 'DOCTOR', $doctorProfileId],
            ['GATEWAY_CLEARING', 'C', null, null],
        ]);
    }

    public function release(string $payoutId, string $doctorProfileId, int $amount, string $currency): void
    {
        $reserve = DB::table('payment_transactions')->where('doctor_payout_id', $payoutId)->where('transaction_type', 'PAYOUT')->value('id');
        if (! is_string($reserve)) {
            throw new LogicException('A payout is released only after it was reserved.');
        }
        $this->post('REVERSAL', $payoutId, $amount, $currency, null, $reserve, [
            ['PAYOUT_CLEARING', 'D', 'DOCTOR', $doctorProfileId],
            ['DOCTOR_PAYABLE', 'C', 'DOCTOR', $doctorProfileId],
        ]);
    }

    /** @param list<array{0: string, 1: string, 2: string|null, 3: string|null}> $lines account, direction, owner type, owner id */
    private function post(string $type, string $payoutId, int $amount, string $currency, ?string $reference, ?string $reverses, array $lines): string
    {
        $id = (string) Str::uuid7();
        $at = now();
        DB::table('payment_transactions')->insert([
            'id' => $id, 'transaction_type' => $type, 'payment_id' => null, 'refund_id' => null, 'doctor_payout_id' => $payoutId,
            'reverses_transaction_id' => $reverses, 'amount' => $amount, 'currency' => $currency, 'provider_reference' => $reference, 'occurred_at' => $at,
        ]);
        DB::table('financial_ledger')->insert(array_map(fn (array $line) => [
            'payment_transaction_id' => $id, 'account_type' => $line[0], 'direction' => $line[1], 'account_owner_type' => $line[2],
            'account_owner_id' => $line[3], 'amount' => $amount, 'currency' => $currency, 'entry_at' => $at,
        ], $lines));

        return $id;
    }
}
