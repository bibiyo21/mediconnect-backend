<?php

namespace App\Modules\Notifications\Services;

use App\Modules\Notifications\Contracts\PushTokens;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Push tokens, one per signed-in device and each token on one device only. A token is never logged or returned.
 */
final class DeviceTokens implements PushTokens
{
    /**
     * Registers or replaces the device's token. The device row is locked, so a sign-out running at the same time either
     * finishes first (and nothing is stored) or waits and then removes what was stored. A token already held by another
     * device moves here: it is the same phone after an account switch, and the last sign-in to register wins.
     *
     * @return bool false when the device has been signed out
     */
    public function register(string $userId, string $userDeviceId, string $provider, string $token): bool
    {
        return DB::transaction(function () use ($userId, $userDeviceId, $provider, $token) {
            $live = DB::table('user_devices')->where('id', $userDeviceId)->where('user_id', $userId)->whereNull('revoked_at')->lockForUpdate()->exists();
            if (! $live) {
                return false;
            }
            DB::table('device_tokens')->where('user_device_id', $userDeviceId)->where('token', '!=', $token)->delete();
            $now = now();
            DB::table('device_tokens')->upsert(
                [['id' => (string) Str::uuid7(), 'user_device_id' => $userDeviceId, 'provider' => $provider, 'token' => $token, 'last_registered_at' => $now, 'invalidated_at' => null, 'created_at' => $now, 'updated_at' => $now]],
                ['token'],
                ['user_device_id', 'provider', 'last_registered_at', 'invalidated_at', 'updated_at'],
            );

            return true;
        }, 3); // two phones swapping tokens at once can deadlock: the loser runs again
    }

    public function forgetDevices(array $userDeviceIds): void
    {
        if ($userDeviceIds !== []) {
            DB::table('device_tokens')->whereIn('user_device_id', $userDeviceIds)->delete();
        }
    }

    public function forgetTokens(array $tokens): void
    {
        if ($tokens !== []) {
            DB::table('device_tokens')->whereIn('token', $tokens)->delete();
        }
    }
}
