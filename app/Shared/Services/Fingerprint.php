<?php

namespace App\Shared\Services;

/**
 * Keyed hash (HMAC-SHA256 with the application key) for values we need to
 * match or rate-limit on without storing them: IP addresses, OTP destinations,
 * one-time codes. Not reversible without the key.
 *
 * Every digest is written with the current APP_KEY. A value that must still be found after a key rotation (a blind index, a stored request
 * hash) is looked up with {@see self::allOf()}, which also tries each key in APP_PREVIOUS_KEYS. Rotating without keeping the old key in
 * APP_PREVIOUS_KEYS until stored digests are rewritten makes those lookups miss (docs/operational-runbook.md).
 */
final class Fingerprint
{
    public static function of(string $value): string
    {
        return hash_hmac('sha256', $value, self::key());
    }

    /**
     * The digest of the value under the current key first, then under each previous key (duplicates removed). For matching a stored digest
     * after a key rotation; a new digest is always written with of().
     *
     * @return list<string>
     */
    public static function allOf(string $value): array
    {
        $digests = [self::of($value)];
        foreach ((array) config('app.previous_keys', []) as $previous) {
            $digests[] = hash_hmac('sha256', $value, self::decode((string) $previous));
        }

        return array_values(array_unique($digests));
    }

    public static function ip(?string $ip): ?string
    {
        return $ip === null || $ip === '' ? null : self::of('ip:'.$ip);
    }

    private static function key(): string
    {
        return self::decode((string) config('app.key'));
    }

    private static function decode(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }
}
