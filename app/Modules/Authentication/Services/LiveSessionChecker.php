<?php

namespace App\Modules\Authentication\Services;

use App\Modules\Authentication\Contracts\LiveSessions;
use App\Modules\Authentication\Enums\DevicePlatform;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Credential check for the realtime sweep. A user is live when the account is ACTIVE and one of:
 *
 * - a FULL-ability (`["*"]`) unexpired access token on a non-revoked device (an MFA-enrolment-only
 *   token cannot call the API, so it does not keep a socket);
 * - an unused, unrevoked, unexpired refresh token on a non-revoked device;
 * - a non-revoked WEB device seen within the web session lifetime plus a margin. A WEB device is
 *   created only by the cookie sign-in (token sign-ins must name IOS or ANDROID, DeviceRules), and
 *   EnsureSignInIsValid refreshes its last_seen_at on authenticated requests (at most every 5
 *   minutes). Redis sessions have no user index, so this is the readable proxy: a browser idle for
 *   session.lifetime + MARGIN_MINUTES is treated as signed out. Every logout, device revocation and
 *   suspension also revokes the device.
 *
 * With a role that needs two-step sign-in, a refresh token and a browser count only when that sign-in gave the code
 * (user_devices.mfa_verified_at, review-book4 A-1): a sign-in without it is limited, but could otherwise keep a channel joined while its
 * access token still had full access. Null means not given. Sockets belong to the account, not the device, so one sign-in with the
 * code keeps all of that account's sockets.
 *
 * A passive page with no REST traffic for that long therefore loses its socket; the client must
 * refetch and re-authenticate on reconnect.
 */
final class LiveSessionChecker implements LiveSessions
{
    /** Slack over the session lifetime for the heartbeat throttle (5 minutes) and clock skew. */
    public const MARGIN_MINUTES = 5;

    private const CHUNK = 1000;

    public function liveUserIds(array $userIds): array
    {
        $live = [];
        foreach (array_chunk(array_values(array_unique($userIds)), self::CHUNK) as $chunk) {
            foreach ($this->liveInChunk($chunk) as $id) {
                $live[$id] = true;
            }
        }

        return array_map('strval', array_keys($live));
    }

    public function liveDeviceIds(array $deviceIds): array
    {
        $now = now();

        return array_values(array_map('strval', DB::table('user_devices as d')
            ->join('users as u', 'u.id', '=', 'd.user_id')->where('u.status', UserStatus::Active->value)
            ->whereIn('d.id', $deviceIds)->whereNull('d.revoked_at')
            ->where(fn ($q) => $q
                ->whereExists(fn ($t) => $t->from('personal_access_tokens as t')->whereColumn('t.user_device_id', 'd.id')
                    ->where(fn ($e) => $e->whereNull('t.expires_at')->orWhere('t.expires_at', '>', $now)))
                ->orWhereExists(fn ($r) => $r->from('auth_refresh_tokens as r')->whereColumn('r.user_device_id', 'd.id')
                    ->whereNull('r.used_at')->whereNull('r.revoked_at')->where('r.expires_at', '>', $now)))
            ->pluck('d.id')->all()));
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private function liveInChunk(array $userIds): array
    {
        $now = now();

        $active = DB::table('users')->whereIn('id', $userIds)->where('status', UserStatus::Active->value)->pluck('id')->all();
        if ($active === []) {
            return [];
        }

        $viaAccessToken = DB::table('personal_access_tokens as t')
            ->join('user_devices as d', 'd.id', '=', 't.user_device_id')
            ->where('t.tokenable_type', (new User)->getMorphClass())
            ->whereIn('t.tokenable_id', $active)
            ->where('t.abilities', json_encode(['*']))
            ->whereNull('d.revoked_at')
            ->where(fn ($q) => $q->whereNull('t.expires_at')->orWhere('t.expires_at', '>', $now))
            ->pluck('t.tokenable_id')->all();

        // A subquery, so the roles cost no query of their own.
        $needsCode = User::query()->whereIn('id', $active)
            ->whereHas('roles', fn (Builder $role) => $role->whereIn('name', array_column(array_filter(Role::cases(), fn (Role $r) => $r->requiresMfa()), 'value')))
            ->select('id');
        $signInCounts = fn (QueryBuilder $q) => $q->whereNotNull('d.mfa_verified_at')->orWhereNotIn('d.user_id', $needsCode);

        $viaRefreshToken = DB::table('auth_refresh_tokens as r')
            ->join('user_devices as d', 'd.id', '=', 'r.user_device_id')
            ->whereIn('d.user_id', $active)
            ->whereNull('d.revoked_at')
            ->whereNull('r.used_at')->whereNull('r.revoked_at')->where('r.expires_at', '>', $now)
            ->where($signInCounts)
            ->pluck('d.user_id')->all();

        $webCutoff = $now->copy()->subMinutes((int) config('session.lifetime') + self::MARGIN_MINUTES);
        $viaWebDevice = DB::table('user_devices as d')
            ->whereIn('d.user_id', $active)->where('d.platform', DevicePlatform::Web->value)->whereNull('d.revoked_at')
            ->where('d.last_seen_at', '>', $webCutoff)
            ->where($signInCounts)
            ->pluck('d.user_id')->all();

        return array_values(array_map('strval', array_unique(array_merge($viaAccessToken, $viaRefreshToken, $viaWebDevice))));
    }
}
