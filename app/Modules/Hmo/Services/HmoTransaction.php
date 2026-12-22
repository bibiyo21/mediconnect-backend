<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Shared\Database\LockTimeoutTransaction;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;

/** One short transaction for a directory change. A lock wait past `hmo.lock_timeout_ms` or a deadlock ends in 409 (nothing changed; the same Idempotency-Key may be retried). */
final class HmoTransaction
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        try {
            return LockTimeoutTransaction::run((int) config('hmo.lock_timeout_ms'), $work);
        } catch (QueryException|DeadlockException $e) {
            // Inside an outer transaction Laravel reports a deadlock as DeadlockException, not QueryException.
            if ($e instanceof DeadlockException || in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw HmoRefused::busy();
            }
            throw $e;
        }
    }
}
