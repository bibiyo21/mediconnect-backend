<?php

/*
 * Payments (increment 6.2). No real provider is chosen yet (D-05). "fake" takes no money and works only when APP_ENV is local or
 * testing; any other value or environment disables payments.
 */
return [
    'driver' => env('PAYMENTS_DRIVER', 'fake'),

    'fake' => [
        // Empty: derived from APP_KEY.
        'webhook_secret' => env('PAYMENTS_FAKE_WEBHOOK_SECRET', ''),
    ],

    'webhook_tolerance_seconds' => 300,

    // Where the provider sends the payer back, one fixed address per client. Never taken from a request; the page carries no result.
    // Outside local and testing both must be set to HTTPS addresses, or no payment can be started.
    'return_urls' => [
        'APP' => env('PAYMENTS_RETURN_URL_APP', 'mediconnect://payments/return'),
        'WEB' => env('PAYMENTS_RETURN_URL_WEB', 'http://localhost:3000/payments/return'),
    ],

    // A closed (failed, expired, cancelled) payment is still asked about this long after its expiry, in case money arrived late.
    // After that only the provider's webhook finds it. A default to confirm with the provider (review 6P-1 O-3).
    'late_check_hours' => (int) env('PAYMENTS_LATE_CHECK_HOURS', 24),

    // A status poll asks the gateway again only after this long.
    'verify_stale_seconds' => 10,

    // Reconciliation leaves younger payments, webhooks and refunds to their own jobs.
    'reconcile_after_minutes' => 2,

    // A refund the gateway has not confirmed after this long goes to manual reconciliation (refunds.needs_review_at).
    'refund_review_after_hours' => 72,

    // Platform commission rule administration (POST /admin/commission-rules). Owner to confirm the numbers.
    'commission' => [
        'currency' => 'PHP',
        // A new rule starts at least this long after it is made, so it never reaches a payment that is already being paid.
        'min_lead_hours' => 24,
        // A rate above this (basis points; 3000 = 30.00%) needs `confirm_high: true`.
        'high_confirm_bps' => 3000,
    ],

    'limits' => [
        'write_per_minute' => 20,
        'read_per_minute' => 60,
        'webhooks_per_minute' => 300,
    ],
];
