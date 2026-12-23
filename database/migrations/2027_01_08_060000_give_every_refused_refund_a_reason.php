<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review 6P-9 n-2 and m-1: a refusal is audited as `refunds.failed`, so the backfill of 2027_01_07_060000 found no reason for it. FAILED always
 * means REFUSED. Data only, safe to repeat; no notice is sent, the refunds are on the needs-review list.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE refunds SET needs_review_at = COALESCE(needs_review_at, now()), review_reason = 'REFUSED'
            WHERE status = 'FAILED' AND review_reason IS NULL");
    }

    /** Nothing to undo: the reason is true with or without this migration. */
    public function down(): void {}
};
