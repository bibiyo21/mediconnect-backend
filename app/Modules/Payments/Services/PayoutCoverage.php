<?php

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;

/**
 * The refund-after-payout guard (docs/financial-ledger.md §3.3). A refund must never be opened, approved, sent or posted when the doctor's
 * share of the payment may already be inside a payout, because releasing it would drive DOCTOR_PAYABLE negative and nothing would record
 * the claw-back. It is the one rule every refund path asks, under the doctor's row lock, so it cannot race a payout being created:
 *
 *  - Time rule. Payouts draw an amount, not a list of payments, so this is conservative: a payment whose appointment was COMPLETED before a
 *    payout that is DRAFT, APPROVED, PROCESSING or PAID was created could be part of it. Cancelling the payout lifts it.
 *  - Balance rule. A refund that releases the doctor's share (a cancellation refund) may never take more than the doctor's DOCTOR_PAYABLE
 *    balance holds, after the commission it returns. Money already reserved or paid out is not in that balance.
 *
 * Lock order of every refund path: doctor row (FOR NO KEY UPDATE, the lock payouts use), then payment, then refund.
 */
final class PayoutCoverage
{
    public const REASON = 'doctor_already_paid';

    public function __construct(private readonly CommissionRules $commissions) {}

    /** The doctor whose payable holds this payment, or null when none does (an extra payment, or one captured on a cancelled booking). */
    public function doctorOf(string $paymentId): ?string
    {
        $doctor = DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')
            ->where('t.payment_id', $paymentId)->where('t.transaction_type', 'PAYMENT_CAPTURE')->where('l.account_type', 'DOCTOR_PAYABLE')
            ->value('l.account_owner_id');

        return is_string($doctor) ? $doctor : null;
    }

    /** Takes the doctor's row lock, the one payouts take first. Call before locking the payment or the refund. */
    public function lockDoctor(string $doctorProfileId): void
    {
        DB::table('doctor_profiles')->where('id', $doctorProfileId)->lock('FOR NO KEY UPDATE')->first(['id']);
    }

    /**
     * Why this payment's refund must not go ahead, or null. Call under the doctor's lock (doctorOf, then lockDoctor). A payment no doctor
     * holds is never refused. Pass the refund to also apply the balance rule.
     */
    public function refusal(string $paymentId, ?Refund $refund = null): ?string
    {
        $doctor = $this->doctorOf($paymentId);
        if ($doctor === null) {
            return null;
        }
        if ($this->mayBeInPayout($paymentId, $refund?->created_at)) {
            return self::REASON;
        }
        if ($refund !== null && in_array($refund->reason_code, Refund::CANCELLATION_REASONS, true)) {
            $returned = $this->commissions->reversalFor($paymentId, $refund->id, $refund->amount);
            if ($this->balance($doctor, $refund->currency) + $returned < $refund->amount) {
                return self::REASON;
            }
        }

        return null;
    }

    /** The doctor's DOCTOR_PAYABLE net (credits less debits), after what payouts reserved or paid. */
    public function balance(string $doctorProfileId, string $currency): int
    {
        return (int) DB::selectOne(<<<'SQL'
            SELECT COALESCE(SUM(CASE WHEN direction = 'C' THEN amount ELSE -amount END), 0)::bigint AS balance
            FROM financial_ledger
            WHERE account_type = 'DOCTOR_PAYABLE' AND account_owner_type = 'DOCTOR' AND account_owner_id = ? AND currency = ?
        SQL, [$doctorProfileId, $currency])->balance;
    }

    /**
     * @param  \DateTimeInterface|null  $refundOpenedAt  when the refund was opened. Money with an open refund is held back from every payout
     *                                                   created after that (DoctorPayableLedger), so only an earlier payout can hold it.
     */
    public function mayBeInPayout(string $paymentId, ?\DateTimeInterface $refundOpenedAt = null): bool
    {
        $opened = $refundOpenedAt?->format('Y-m-d H:i:s.uP');

        return DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM payments p
                JOIN appointments a ON a.id = p.payable_id AND p.payable_type = 'APPOINTMENT' AND a.status = 'COMPLETED'
                JOIN LATERAL (SELECT MAX(h.occurred_at) AS at FROM appointment_status_history h WHERE h.appointment_id = a.id AND h.to_status = 'COMPLETED') c ON TRUE
                JOIN doctor_payouts d ON d.doctor_profile_id = a.doctor_profile_id AND d.currency = p.currency
                    AND d.status IN ('DRAFT', 'APPROVED', 'PROCESSING', 'PAID') AND d.created_at >= c.at AND (?::timestamptz IS NULL OR d.created_at <= ?::timestamptz)
                WHERE p.id = ?
            ) AS covered
        SQL, [$opened, $opened, $paymentId])->covered === true;
    }
}
