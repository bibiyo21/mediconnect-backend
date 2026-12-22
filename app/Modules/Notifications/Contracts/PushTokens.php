<?php

namespace App\Modules\Notifications\Contracts;

/** Removes push tokens: when a sign-in ends (Authentication) and when the provider reports a token dead (a PushGateway). */
interface PushTokens
{
    /** @param list<string> $userDeviceIds */
    public function forgetDevices(array $userDeviceIds): void;

    /** @param list<string> $tokens */
    public function forgetTokens(array $tokens): void;
}
