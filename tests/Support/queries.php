<?php

use Illuminate\Support\Facades\DB;

/**
 * How many queries a request runs, for the tests that hold a list to the same number for one row as for several
 * (performance-engineering-standards.md). The session's first request may also touch the device: make one before counting.
 */
function query_count(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}
