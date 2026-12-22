<?php

namespace App\Shared\Database;

use Illuminate\Support\Facades\DB;

/**
 * Serializes the plain-count caps on holds and HMO bookings: one account's and one patient's run one at a time. Held until the transaction
 * ends. Always the account first, then the patient, and both before any row lock.
 */
final class BookingLocks
{
    public static function take(string $userId, string $patientProfileId): void
    {
        foreach (["booking-account:{$userId}", "booking-patient:{$patientProfileId}"] as $key) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }
}
