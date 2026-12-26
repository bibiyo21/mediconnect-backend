<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking fees increment 10: the accepted terms also say what a missed visit returns and how late counts as missed (review book5 A-2).
 *
 * Both columns are empty on every booking accepted before this: those keep the refund outcome they were promised, and that is how they are
 * told apart. No existing row is changed. Run at a quiet time and repeat it if it gives up on a lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        Schema::table('appointment_terms', function (Blueprint $table) {
            $table->smallInteger('noshow_refund_percent')->nullable();
            $table->integer('late_grace_minutes')->nullable();
        });
        DB::statement('ALTER TABLE appointment_terms ADD CONSTRAINT appointment_terms_no_show_check CHECK (
            (noshow_refund_percent IS NULL) = (late_grace_minutes IS NULL)
            AND (noshow_refund_percent IS NULL OR noshow_refund_percent BETWEEN 0 AND 100)
            AND (late_grace_minutes IS NULL OR late_grace_minutes >= 0))');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('LOCK TABLE appointment_terms IN ACCESS EXCLUSIVE MODE');
        // What a patient accepted is not deleted as a rollback step.
        if (DB::table('appointment_terms')->whereNotNull('noshow_refund_percent')->exists()) {
            throw new RuntimeException('Cannot roll back: bookings were accepted under refund terms.');
        }
        DB::statement('ALTER TABLE appointment_terms DROP CONSTRAINT IF EXISTS appointment_terms_no_show_check');
        Schema::table('appointment_terms', function (Blueprint $table) {
            $table->dropColumn(['noshow_refund_percent', 'late_grace_minutes']);
        });
    }
};
