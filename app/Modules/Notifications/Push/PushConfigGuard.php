<?php

namespace App\Modules\Notifications\Push;

use RuntimeException;

/** Refuses an unsafe or unknown push configuration at boot, so a LOCAL driver cannot reach production by accident. */
final class PushConfigGuard
{
    public const DRIVERS = ['log', 'disabled', 'fake'];

    public static function assertSafe(string $environment, string $driver): void
    {
        if (! in_array($driver, self::DRIVERS, true)) {
            throw new RuntimeException("Unknown PUSH_DRIVER [{$driver}]; use one of: ".implode(', ', self::DRIVERS).'.');
        }
        if (! in_array($environment, ['local', 'testing'], true) && $driver !== 'disabled') {
            throw new RuntimeException("PUSH_DRIVER={$driver} is for LOCAL and testing use only and is refused elsewhere; use \"disabled\" until real push delivery exists.");
        }
    }
}
