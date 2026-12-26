<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Contracts\DoctorPayable;
use App\Modules\Payments\Models\Refund;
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
    public function withdrawable(string $doctorProfileId, string $currency, CarbonImmutable $heldBefore): int
    {
        $parts = $this->withdrawableParts($doctorProfileId, $currency, $heldBefore);

        return $parts['completed'] + $parts['kept'];
    }

    public function withdrawableParts(string $doctorProfileId, string $currency, CarbonImmutable $heldBefore): array
    {
        // One statement = one snapshot: the earned totals, the open refunds and the reserved total always agree with each other.
        // A payment belongs to exactly one appointment, and an appointment is in exactly one status, so a payment is in at most one of the two
        // earned sums: money is never counted twice. Payouts draw an amount, so what they reserved is taken off the sum, never per payment.
        $reasons = implode(', ', array_fill(0, count(Refund::CANCELLATION_REASONS), '?'));
        $row = DB::selectOne(str_replace('__REASONS__', $reasons, <<<'SQL'
            WITH doctor_lines AS (
                SELECT t.payment_id, l.amount * CASE WHEN l.direction = 'C' THEN 1 ELSE -1 END AS signed
                FROM financial_ledger l
                JOIN payment_transactions t ON t.id = l.payment_transaction_id
                WHERE l.account_type = 'DOCTOR_PAYABLE' AND l.account_owner_type = 'DOCTOR' AND l.account_owner_id = ? AND l.currency = ?
            ), earned AS (
                SELECT payment_id, SUM(signed) AS net FROM doctor_lines WHERE payment_id IS NOT NULL GROUP BY payment_id
            ), eligible AS (
                SELECT e.net, (a.status = 'COMPLETED') AS completed,
                       EXISTS (SELECT 1 FROM appointment_status_history h WHERE h.appointment_id = a.id AND h.to_status = a.status AND h.occurred_at <= ?) AS ripe
                FROM earned e
                JOIN payments p ON p.id = e.payment_id AND p.payable_type = 'APPOINTMENT'
                JOIN appointments a ON a.id = p.payable_id AND a.status IN ('COMPLETED', 'CANCELLED', 'NO_SHOW')
                WHERE NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id AND r.status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED'))
                  -- Kept money (a cancelled or no-show appointment) is the doctor's only when no refund is still owed: either the appointment
                  -- gave no entitlement, or the refund that was asked for has been decided (SUCCEEDED left the remainder, REJECTED left the whole).
                  -- An entitlement with no refund row (not opened yet, or needing a person) is held, never paid out.
                  AND (a.status = 'COMPLETED'
                       OR COALESCE(a.refund_eligibility, 'NONE') = 'NONE'
                       -- Only a cancellation refund posts the release of the doctor's share (SystemRefunds::book); a SERVICE_ISSUE or ADMIN refund does not,
                       -- so it never unlocks a payment whose entitlement still needs a person (review m-1).
                       OR EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id AND r.reason_code IN (__REASONS__)))
            )
            SELECT COALESCE((SELECT SUM(net) FROM eligible WHERE completed AND ripe), 0)::bigint AS completed,
                   COALESCE((SELECT SUM(net) FROM eligible WHERE NOT completed AND ripe), 0)::bigint AS kept,
                   COALESCE((SELECT SUM(net) FROM eligible WHERE NOT ripe), 0)::bigint AS on_hold,
                   COALESCE((SELECT SUM(e.net) FROM earned e WHERE EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = e.payment_id
                       AND r.status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED'))), 0)::bigint AS open_refunds,
                   COALESCE((SELECT -SUM(signed) FROM doctor_lines WHERE payment_id IS NULL), 0)::bigint AS reserved,
                   COALESCE((SELECT SUM(signed) FROM doctor_lines), 0)::bigint AS balance
        SQL), [$doctorProfileId, $currency, $heldBefore->utc()->format('Y-m-d H:i:s.uP'), ...Refund::CANCELLATION_REASONS]);

        // Reserved money is taken off the completed part first, then the kept part (a payout does not say which payments it covers).
        $completed = (int) $row->completed;
        $reserved = (int) $row->reserved;
        $completedLeft = max(0, $completed - $reserved);
        $keptLeft = (int) $row->kept - max(0, $reserved - $completed);
        $total = max(0, min($completedLeft + $keptLeft, (int) $row->balance)); // never above the whole DOCTOR_PAYABLE balance
        $completedPart = min($completedLeft, $total);

        return ['completed' => $completedPart, 'kept' => $total - $completedPart,
            'on_hold' => max(0, (int) $row->on_hold), 'open_refunds' => max(0, (int) $row->open_refunds)];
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
