<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Booking fees increment 6 (booking-fees-design.md sections 4 and 7): the last moment a clinic has to answer a booking that waits for its
 * approval. Existing rows: null, which is "not waiting on a clinic", so no row changes meaning. A waiting self-pay booking must have one;
 * an HMO row left in PENDING_CONFIRMATION from before 2026-12-22 keeps ending with its hold, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestampTz('confirm_by')->nullable();
        });
        DB::statement("ALTER TABLE appointments ADD CONSTRAINT appointments_confirm_by_check CHECK (status <> 'PENDING_CONFIRMATION' OR payer_type = 'HMO' OR confirm_by IS NOT NULL)");
        // The expiry job's query, every minute. Only waiting rows are in it, so it stays small and costs nothing for other bookings.
        DB::statement("CREATE INDEX appointments_confirm_by_waiting ON appointments (confirm_by) WHERE status = 'PENDING_CONFIRMATION'");
    }

    public function down(): void
    {
        // Without the deadline nothing would ever end these waits.
        if (DB::table('appointments')->where('status', 'PENDING_CONFIRMATION')->whereNotNull('confirm_by')->exists()) {
            throw new RuntimeException('Bookings are waiting for the clinic. Approve, decline or let them expire before rolling this back.');
        }
        DB::statement('DROP INDEX appointments_confirm_by_waiting');
        DB::statement('ALTER TABLE appointments DROP CONSTRAINT appointments_confirm_by_check');
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('confirm_by');
        });
    }
};
