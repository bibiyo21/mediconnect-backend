<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 6M-6: paging an inbox, the retention purge, and one push token per signed-in device.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX ix_notifications_inbox ON notifications (notifiable_id, created_at DESC, id DESC)');
        DB::statement('CREATE INDEX ix_notifications_created ON notifications (created_at)');
        // Keep the latest registration of a device; a token is re-registered by the app, so nothing is lost.
        DB::statement('DELETE FROM device_tokens a USING device_tokens b WHERE a.user_device_id = b.user_device_id AND (a.last_registered_at, a.id) < (b.last_registered_at, b.id)');
        DB::statement('CREATE UNIQUE INDEX device_tokens_device_unique ON device_tokens (user_device_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS device_tokens_device_unique');
        DB::statement('DROP INDEX IF EXISTS ix_notifications_created');
        DB::statement('DROP INDEX IF EXISTS ix_notifications_inbox');
    }
};
