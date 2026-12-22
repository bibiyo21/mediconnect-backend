<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * 7A-3: a submission asked to give more information (NEEDS_INFO) is still open, so a second patient typing the same name must collapse onto it
 * and not start a parallel submission. The 7A-1 unique index only covered PENDING_REVIEW; it now covers both open states (§13.5, scenario 7).
 * Fails if two open rows already share a key, which only a manual insert could have made.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS uq_open_submission_key');
        DB::statement("CREATE UNIQUE INDEX uq_open_submission_key ON hmo_submissions (match_key) WHERE status IN ('PENDING_REVIEW', 'NEEDS_INFO')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS uq_open_submission_key');
        DB::statement("CREATE UNIQUE INDEX uq_open_submission_key ON hmo_submissions (match_key) WHERE status = 'PENDING_REVIEW'");
    }
};
