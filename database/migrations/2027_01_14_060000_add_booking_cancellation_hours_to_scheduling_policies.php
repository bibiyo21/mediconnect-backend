<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cancellation hours a clinic sets with its DEADLINE rule (booking fees increment 5). A column of their own, because
 * `free_cancellation_hours` is read field by field for every booking: what a clinic saves must reach a booking only while the platform
 * switch is on. Null on every row that exists, so no row changes its meaning and there is no backfill. A DEADLINE row has hours in one of
 * the two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduling_policies', function (Blueprint $table) {
            $table->integer('booking_cancellation_hours')->nullable();
        });
        $this->deadlineNeeds('COALESCE(booking_cancellation_hours, free_cancellation_hours)');
        DB::statement("ALTER TABLE scheduling_policies ADD CONSTRAINT scheduling_policies_booking_hours_check CHECK (
            booking_cancellation_hours IS NULL OR (cancellation_rule IS NOT DISTINCT FROM 'DEADLINE' AND booking_cancellation_hours BETWEEN 0 AND 720))");
    }

    public function down(): void
    {
        // A deadline whose only hours were the clinic's cannot stay a deadline without them.
        DB::statement("UPDATE scheduling_policies SET cancellation_rule = NULL, booking_cancellation_hours = NULL WHERE cancellation_rule = 'DEADLINE' AND free_cancellation_hours IS NULL");
        $this->deadlineNeeds('free_cancellation_hours');
        // Its own check goes with the column.
        Schema::table('scheduling_policies', fn (Blueprint $table) => $table->dropColumn('booking_cancellation_hours'));
    }

    private function deadlineNeeds(string $hours): void
    {
        DB::statement('ALTER TABLE scheduling_policies DROP CONSTRAINT scheduling_policies_booking_check');
        DB::statement("ALTER TABLE scheduling_policies ADD CONSTRAINT scheduling_policies_booking_check CHECK (
            (approval_mode IS NULL OR approval_mode IN ('AUTO', 'MANUAL'))
            AND (cancellation_rule IS NULL OR cancellation_rule IN ('FREE', 'DEADLINE', 'NON_REFUNDABLE'))
            AND (cancellation_rule IS DISTINCT FROM 'DEADLINE' OR {$hours} IS NOT NULL)
            AND (desk_methods IS NULL OR (cardinality(desk_methods) > 0 AND array_ndims(desk_methods) = 1 AND array_lower(desk_methods, 1) = 1 AND desk_methods <@ ARRAY['CASH', 'CARD', 'BANK_TRANSFER', 'OTHER']::varchar[])))");
    }
};
