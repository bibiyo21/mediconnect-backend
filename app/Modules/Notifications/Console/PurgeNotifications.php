<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Authentication\Contracts\LiveSessions;
use App\Modules\Notifications\Contracts\PushTokens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Retention: in-app notifications and their delivery rows (cascade) are deleted after `notifications.retention_days`. */
final class PurgeNotifications extends Command
{
    protected $signature = 'notifications:purge';

    protected $description = 'Delete in-app notifications older than the retention period, and push tokens of signed-out phones';

    public function handle(LiveSessions $sessions, PushTokens $pushTokens): int
    {
        $cutoff = now()->subDays(max(30, (int) config('notifications.retention_days')));
        $deleted = 0;
        do {
            // In batches, so no single statement holds its locks for long.
            $batch = DB::table('notifications')->whereIn('id', DB::table('notifications')->where('created_at', '<', $cutoff)->limit(1000)->select('id'))->delete();
            $deleted += $batch;
        } while ($batch > 0);

        $this->info("Deleted {$deleted} notifications.");

        // A phone whose sign-in expired is never ended by anything, so its token would stay for good.
        DB::table('device_tokens')->select(['id', 'user_device_id'])->chunkById(500, function ($rows) use ($sessions, $pushTokens) {
            $devices = array_values(array_map(fn (object $row) => (string) $row->user_device_id, $rows->all()));
            $pushTokens->forgetDevices(array_values(array_diff($devices, $sessions->liveDeviceIds($devices))));
        });

        return self::SUCCESS;
    }
}
