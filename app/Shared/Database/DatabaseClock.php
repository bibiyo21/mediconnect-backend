<?php

namespace App\Shared\Database;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The time judged decisions (role grants, appointment completion) use: PostgreSQL's clock_timestamp(), read inside the caller's transaction, so every app server agrees
 * and the CHECK `decided_at < expires_at` compares two values from one clock (sec-financegrant L-2). clock_timestamp() (not now()) is the
 * moment of the read, after any lock wait, not the start of the transaction.
 *
 * A test that has frozen Laravel's clock (travelTo) gets that frozen time instead, so boundary tests can stand on an exact instant. Production
 * never sets a test clock.
 */
final class DatabaseClock
{
    public function now(): CarbonImmutable
    {
        if (CarbonImmutable::hasTestNow()) {
            return CarbonImmutable::now();
        }
        $row = DB::selectOne('SELECT clock_timestamp() AS now');

        return CarbonImmutable::parse((string) $row->now)->utc();
    }
}
