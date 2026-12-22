<?php

namespace App\Modules\Notifications\Contracts;

/** Removes an account's own in-app notices and push switches when the account is anonymised. */
interface ErasesNotifications
{
    /** Must run inside the caller's transaction. */
    public function eraseFor(string $userId): void;
}
