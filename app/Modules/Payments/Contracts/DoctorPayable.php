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
     * Minor units the doctor may be paid now, from the ledger in one statement (so a refund that commits meanwhile is seen whole): the
     * `DOCTOR_PAYABLE` credits of payments whose appointment is COMPLETED (recorded at or before $completedBefore) and that have no open refund,
     * less everything already reserved for payouts, and never above the doctor's whole payable balance. Never negative.
     */
    public function withdrawable(string $doctorProfileId, string $currency, CarbonImmutable $completedBefore): int;

    /** Moves the amount out of the doctor's payable into payout clearing. Returns the posting id. */
    public function reserve(string $payoutId, string $doctorProfileId, int $amount, string $currency): string;

    /** The transfer was made: the money leaves payout clearing and the platform's funds. */
    public function settle(string $payoutId, string $doctorProfileId, int $amount, string $currency, string $bankReference): void;

    /** The payout was cancelled: the reserved amount returns to the doctor's payable. */
    public function release(string $payoutId, string $doctorProfileId, int $amount, string $currency): void;
}
