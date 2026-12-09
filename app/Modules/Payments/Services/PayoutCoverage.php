<?php

namespace App\Modules\Payments\Services;

use Illuminate\Support\Facades\DB;

/**
 * Whether a payment's doctor share may already be inside a payout. Payouts are an amount drawn from the doctor's whole withdrawable
 * balance, not a list of payments, so this is conservative: a payment that was COMPLETED before a payout that is not cancelled or failed
 * (DRAFT, APPROVED, PROCESSING, PAID) was created could be part of it. A refund then needs a person and a claw-back that does not exist
 * yet, so it is refused instead of driving DOCTOR_PAYABLE negative (docs/financial-ledger.md §3.3).
 */
final class PayoutCoverage
{
    public function mayBeInPayout(string $paymentId): bool
    {
        return DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM payments p
                JOIN appointments a ON a.id = p.payable_id AND p.payable_type = 'APPOINTMENT' AND a.status = 'COMPLETED'
                JOIN LATERAL (SELECT MAX(h.occurred_at) AS at FROM appointment_status_history h WHERE h.appointment_id = a.id AND h.to_status = 'COMPLETED') c ON TRUE
                JOIN doctor_payouts d ON d.doctor_profile_id = a.doctor_profile_id AND d.currency = p.currency
                    AND d.status IN ('DRAFT', 'APPROVED', 'PROCESSING', 'PAID') AND d.created_at >= c.at
                WHERE p.id = ?
            ) AS covered
        SQL, [$paymentId])->covered === true;
    }
}
