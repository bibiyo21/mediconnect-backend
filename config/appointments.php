<?php

/*
 * Appointment booking (increment 6.1).
 *
 * D-22 starting values (architecture.md §3): proposed, NOT yet confirmed by
 * business and legal. Used only for a field no scheduling_policies row sets.
 * The values in force are copied to appointments.policy_snapshot at booking.
 */
return [
    'policy_defaults' => [
        'free_cancellation_hours' => 24,
        'late_grace_minutes' => 15,
        'noshow_refund_percent' => 0,
        'doctor_cancel_refund_percent' => 100,
    ],

    // Upcoming appointments to be paid at the clinic (booking fees increment 7): they hold a doctor's time with nothing paid.
    'unpaid_limits' => [
        'upcoming_per_patient' => 3,
        'upcoming_per_account' => 5,
    ],

    'lock_timeout_ms' => (int) env('APPOINTMENTS_LOCK_TIMEOUT_MS', 3000),

    'limits' => [
        'write_per_minute' => 20,
        'read_per_minute' => 60,
        'awaiting_per_minute' => 60,
    ],
];
