<?php

namespace App\Modules\Authentication\Contracts;

/**
 * Whether a user still holds a credential that could open a connection (increment 5.6-0, realtime
 * reconciliation). Other modules ask this contract and never read the authentication tables.
 */
interface LiveSessions
{
    /**
     * Of the given user ids, those that are ACTIVE accounts holding at least one live credential:
     * a full-ability unexpired access token or an unused unexpired refresh token on a non-revoked
     * device, or a non-revoked WEB (browser) device seen within the session lifetime plus a small
     * margin (web sessions live in Redis and cannot be listed per user, so the device heartbeat
     * stands for them; see LiveSessionChecker). With a role that needs two-step sign-in, the refresh
     * token or browser device counts only when that sign-in gave the code.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function liveUserIds(array $userIds): array;

    /**
     * Of the given device ids, those still signed in: not revoked, and holding an unexpired access token or an unused
     * unexpired refresh token. A sign-in that simply ran out is not one.
     *
     * @param  list<string>  $deviceIds
     * @return list<string>
     */
    public function liveDeviceIds(array $deviceIds): array;
}
