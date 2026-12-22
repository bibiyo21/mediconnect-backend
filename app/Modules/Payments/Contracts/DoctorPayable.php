<?php

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/**
 * What Payouts needs from the ledger (docs/financial-ledger.md §3.3). Payments owns the ledger, so every posting is made here.
 * reserve(), settle() and release() must run inside the caller's transaction, after it has locked the doctor.
 */
interface DoctorPayable
{
    /**
     * Minor units the doctor may be paid now (the sum of withdrawableParts()). Never negative.
     */
    public function withdrawable(string $doctorProfileId, string $currency, CarbonImmutable $heldBefore): int;

    /**
     * The same amount in its two parts, from the ledger in one statement (so a refund that commits meanwhile is seen whole). It is the
     * `DOCTOR_PAYABLE` net of payments with no open refund whose appointment reached a terminal status at or before $heldBefore:
     *  - `completed`: the appointment is COMPLETED;
     *  - `kept`: money the doctor keeps from a CANCELLED or NO_SHOW appointment (no refund entitlement, or its refund was decided: the remainder
     *    after a partial refund, or all of it when the refund was rejected). An entitlement with no refund opened yet is held back.
     * Less everything already reserved for payouts (taken off `completed` first), and never above the doctor's whole payable balance.
     *
     * Two more amounts that are NOT payable and are in neither part above:
     *  - `on_hold`: the visit ended, but not yet $heldBefore (and no refund is open);
     *  - `open_refunds`: the doctor's share of payments with a refund still open (whatever the visit's status).
     *
     * @return array{completed: int, kept: int, on_hold: int, open_refunds: int}
     */
    public function withdrawableParts(string $doctorProfileId, string $currency, CarbonImmutable $heldBefore): array;

    /** Moves the amount out of the doctor's payable into payout clearing. Returns the posting id. */
    public function reserve(string $payoutId, string $doctorProfileId, int $amount, string $currency): string;

    /** The transfer was made: the money leaves payout clearing and the platform's funds. */
    public function settle(string $payoutId, string $doctorProfileId, int $amount, string $currency, string $bankReference): void;

    /** The payout was cancelled: the reserved amount returns to the doctor's payable. */
    public function release(string $payoutId, string $doctorProfileId, int $amount, string $currency): void;
}
