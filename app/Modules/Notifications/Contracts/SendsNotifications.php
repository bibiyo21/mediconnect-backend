<?php

namespace App\Modules\Notifications\Contracts;

/**
 * An in-app notification for one user (architecture.md §15.2, CLAUDE.md §18.3).
 *
 * The `notifications` row is written in the caller's transaction, so it exists if and only if
 * the change committed. After commit, a `NotificationCreated` hint goes to `presence-user.{id}`
 * and a push is queued. Text must be generic: never a diagnosis, prescription, membership
 * number or patient name, because push text shows on a lock screen.
 */
interface SendsNotifications
{
    /**
     * @param  array<string, scalar|null>  $data  identifiers only (for example a location id), merged into the row's `data`. `push_title` and `push_body`,
     *                                            when given, are what the push shows instead of `title` and `body` (the in-app text may say more than a lock screen should)
     * @param  bool  $push  false keeps the notice in the app only: no push delivery is recorded or queued (operational notices such as a walk-in call)
     * @return string the notification id
     */
    public function notify(string $userId, string $type, string $title, string $body, array $data = [], bool $push = true): string;
}
