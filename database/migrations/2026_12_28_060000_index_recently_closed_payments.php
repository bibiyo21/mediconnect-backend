<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Reconciliation asks about recently closed payments again, in case money arrived late. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX ix_payments_closed_recent ON payments (expires_at) WHERE status IN ('FAILED', 'EXPIRED', 'CANCELLED') AND failure_code IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ix_payments_closed_recent');
    }
};
