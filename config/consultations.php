<?php

/*
 * Consultations and care relationships (Phase 5). Validated when the application boots (ConsultationsConfig).
 */
return [
    // A walk-in care relationship lasts until the end of the visit's local day (the clinic's timezone) plus this many days.
    'care_access_days' => env('CONSULTATIONS_CARE_ACCESS_DAYS', 7),

    // How long a start or end waits for a competing row lock before it answers 409 CONCURRENT_MODIFICATION (milliseconds).
    'lock_timeout_ms' => env('CONSULTATIONS_LOCK_TIMEOUT_MS', 3000),

    'limits' => [
        // Start, end and complete, per user per minute.
        'write_per_minute' => env('CONSULTATIONS_WRITE_PER_MINUTE', 30),
        // Reads of consultations (list and detail), per user per minute.
        'read_per_minute' => env('CONSULTATIONS_READ_PER_MINUTE', 120),
    ],

    // D-46: joining an online visit opens this long before its start and closes this long after its planned end.
    'join_opens_minutes_before' => 15,
    'join_closes_minutes_after' => 30,
];
