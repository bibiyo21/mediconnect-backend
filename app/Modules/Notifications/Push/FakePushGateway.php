<?php

namespace App\Modules\Notifications\Push;

use App\Modules\Notifications\Contracts\PushGateway;
use App\Modules\Notifications\Contracts\PushTokens;

/**
 * LOCAL and test stand-in for a push provider (refused in production): accepts every push, contacts nobody and logs
 * nothing. A token starting `dead-` is answered as a provider answers an uninstalled app: it is removed.
 */
final class FakePushGateway implements PushGateway
{
    public const DEAD_PREFIX = 'dead-';

    /** @var list<array{notification_id: string, type: string, title: string, body: string, devices: int}> */
    public array $sent = [];

    public function __construct(private readonly PushTokens $tokens) {}

    public function send(string $notificationId, string $type, string $title, string $body, array $deviceTokens, string $collapseKey): bool
    {
        $dead = array_values(array_filter($deviceTokens, fn (string $t) => str_starts_with($t, self::DEAD_PREFIX)));
        $this->tokens->forgetTokens($dead);
        $devices = count($deviceTokens) - count($dead);
        if ($devices === 0) {
            return false;
        }
        $this->sent[] = ['notification_id' => $notificationId, 'type' => $type, 'title' => $title, 'body' => $body, 'devices' => $devices];

        return true;
    }
}
