<?php

namespace App\Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Retention: in-app notifications and their delivery rows (cascade) are deleted after `notifications.retention_days`. */
final class PurgeNotifications extends Command
{
    protected $signature = 'notifications:purge';

    protected $description = 'Delete in-app notifications older than the retention period';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(30, (int) config('notifications.retention_days')));
        $deleted = 0;
        do {
            // In batches, so no single statement holds its locks for long.
            $batch = DB::table('notifications')->whereIn('id', DB::table('notifications')->where('created_at', '<', $cutoff)->limit(1000)->select('id'))->delete();
            $deleted += $batch;
        } while ($batch > 0);

        $this->info("Deleted {$deleted} notifications.");

        return self::SUCCESS;
    }
}
