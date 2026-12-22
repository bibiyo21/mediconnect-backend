<?php

namespace App\Modules\Hmo\Contracts;

use Closure;

/** How other modules write a row that names an HMO organization without racing a merge (§13.7). */
interface OrganizationLocks
{
    /**
     * One short transaction; a lock wait or deadlock is 409.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function transaction(Closure $work): mixed;

    /**
     * Inside {@see self::transaction()}: locks the organization FOR SHARE. 404 when unknown, 409 `hmo_merged` when merged away, and with
     * $requireListed 422 `hmo_not_verified` unless it is active and verified (D-29). Call it before locking any child row.
     */
    public function lockForUse(string $hmoId, bool $requireListed = true, bool $allowMerged = false): \stdClass;
}
