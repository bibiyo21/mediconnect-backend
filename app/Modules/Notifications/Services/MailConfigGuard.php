<?php

namespace App\Modules\Notifications\Services;

use RuntimeException;

/** Refuses the log mailer in production: it writes recipient addresses and one-time codes into the application log. */
final class MailConfigGuard
{
    public static function assertSafe(string $environment, string $mailer): void
    {
        if ($environment === 'production' && $mailer === 'log') {
            throw new RuntimeException('MAIL_MAILER=log is for LOCAL use and is refused in production.');
        }
    }
}
