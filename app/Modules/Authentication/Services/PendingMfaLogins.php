<?php

namespace App\Modules\Authentication\Services;

use App\Shared\Services\Fingerprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The first factor passed; the second factor is still owed. Held in Redis for
 * a few minutes with an attempt counter. Nothing secret is stored here.
 */
final class PendingMfaLogins
{
    /**
     * @param  array<string, mixed>  $deviceInfo
     * @param  string  $passwordHash  only its fingerprint is kept, to refuse the sign-in if the password changes meanwhile
     * @return array{id: string, expires_at: string}
     */
    public function start(string $userId, string $passwordHash, array $deviceInfo, bool $web = false): array
    {
        $id = (string) Str::uuid7();
        $expiresAt = now()->addMinutes((int) config('authentication.mfa.pending_login_minutes'));

        Cache::put($this->key($id), ['user_id' => $userId, 'password' => Fingerprint::of($passwordHash), 'device' => $deviceInfo, 'web' => $web, 'attempts' => 0], $expiresAt);

        return ['id' => $id, 'expires_at' => $expiresAt->toIso8601ZuluString()];
    }

    /** @return array{user_id: string, password?: string, device: array<string, mixed>, web?: bool, attempts: int}|null */
    public function find(string $id): ?array
    {
        /** @var array{user_id: string, password?: string, device: array<string, mixed>, web?: bool, attempts: int}|null $pending */
        $pending = Cache::get($this->key($id));

        return is_array($pending) ? $pending : null;
    }

    /** Counts a failed attempt; drops the pending login once attempts run out. */
    public function fail(string $id): void
    {
        $pending = $this->find($id);

        if ($pending === null) {
            return;
        }

        $pending['attempts']++;

        if ($pending['attempts'] >= (int) config('authentication.mfa.max_attempts')) {
            $this->finish($id);

            return;
        }

        Cache::put($this->key($id), $pending, now()->addMinutes((int) config('authentication.mfa.pending_login_minutes')));
    }

    /** @param array{password?: string} $pending */
    public function samePassword(array $pending, string $passwordHash): bool
    {
        return isset($pending['password']) && hash_equals($pending['password'], Fingerprint::of($passwordHash));
    }

    public function finish(string $id): void
    {
        Cache::forget($this->key($id));
    }

    private function key(string $id): string
    {
        return 'mfa_login:'.$id;
    }
}
