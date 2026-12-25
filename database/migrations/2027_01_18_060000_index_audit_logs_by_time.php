<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The audit list reads newest first without a filter (`GET /admin/audit-logs`), and no index started with the time: every partition was
 * read and sorted. Created on the parent, so present and future partitions get it. Building it blocks audit writes while it runs; once the
 * table is large, build each partition's index CONCURRENTLY first and attach it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX audit_logs_newest_idx ON audit_logs (occurred_at DESC, id DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS audit_logs_newest_idx');
    }
};
