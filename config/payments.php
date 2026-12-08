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

    // A status poll asks the gateway again only after this long.
    'verify_stale_seconds' => 10,

    // Reconciliation leaves younger payments, webhooks and refunds to their own jobs.
    'reconcile_after_minutes' => 2,

    // A refund the gateway has not confirmed after this long goes to manual reconciliation (refunds.needs_review_at).
    'refund_review_after_hours' => 72,

    'limits' => [
        'write_per_minute' => 20,
        'read_per_minute' => 60,
        'webhooks_per_minute' => 300,
    ],
];
