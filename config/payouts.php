<?php

/*
 * Doctor payouts by manual bank transfer (D-08). Every number here is a default the owner has not decided yet (docs/financial-ledger.md §6).
 */
return [
    'currency' => 'PHP',

    // The smallest payout, in minor units (centavos): PHP 500.00. Owner to confirm.
    'minimum_amount' => 50000,

    // Money of a COMPLETED appointment becomes withdrawable this many days after the completion was recorded; money the doctor keeps from a
    // CANCELLED or NO_SHOW appointment, this many days after the cancellation or the no-show (owner rule HAG-86). Owner to confirm the number.
    'hold_days_after_completion' => 3,

    // A payout is refused for this long after the doctor's destination account was set or changed (account takeover guard). Owner to confirm.
    'account_change_hold_hours' => 24,

    'limits' => [
        'write_per_minute' => 20,
        'read_per_minute' => 60,
    ],
];
