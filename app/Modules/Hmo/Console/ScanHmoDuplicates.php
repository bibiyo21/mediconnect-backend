<?php

namespace App\Modules\Hmo\Console;

use App\Modules\Hmo\Services\HmoDuplicates;
use Illuminate\Console\Command;

/** Queues duplicate candidates for every organization (§13.6). Queues for review only; never merges. Safe to run again: a known pair is never reopened. */
final class ScanHmoDuplicates extends Command
{
    protected $signature = 'hmo:scan-duplicates';

    protected $description = 'Queue possible duplicate HMO organizations for administrator review';

    public function handle(HmoDuplicates $duplicates): int
    {
        $this->info('Queued '.$duplicates->scanAll().' new pair(s) for review.');

        return self::SUCCESS;
    }
}
