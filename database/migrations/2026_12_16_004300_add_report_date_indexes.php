<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for GET /admin/reports, which filters bookings by `created_at`, captured payments by `paid_at` and refunds by `created_at`
 * over a date range. Indexes only: no data or constraint changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS ix_appointments_created_at ON appointments (created_at)');
        DB::statement('CREATE INDEX IF NOT EXISTS ix_payments_paid_at ON payments (paid_at) WHERE paid_at IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS ix_refunds_created_at ON refunds (created_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ix_refunds_created_at');
        DB::statement('DROP INDEX IF EXISTS ix_payments_paid_at');
        DB::statement('DROP INDEX IF EXISTS ix_appointments_created_at');
    }
};
