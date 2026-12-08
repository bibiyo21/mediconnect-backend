<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-22b: a doctor or clinic proposes a new time; nothing moves until the patient or guardian accepts. The proposed time is an ordinary
 * hold (appointment_slot_reservations), so the hold constraints protect it. One open proposal per appointment.
 *
 * appointments.free_cancel_until: a free-cancel cutoff that had already passed when a proposal was accepted. NULL means the cutoff follows
 * starts_at; a value never gives a later cutoff than that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_reschedule_proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('appointment_id')->constrained('appointments')->restrictOnDelete();
            $table->foreignUuid('reservation_id')->unique()->constrained('appointment_slot_reservations')->restrictOnDelete();
            $table->foreignUuid('proposed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('proposed_by_party', 10);
            $table->string('status', 12)->default('PENDING');
            $table->timestampTz('expires_at');
            $table->foreignUuid('resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['appointment_id', 'created_at']);
        });
        DB::statement("ALTER TABLE appointment_reschedule_proposals ADD CONSTRAINT appointment_reschedule_proposals_values_check CHECK (
            proposed_by_party IN ('DOCTOR', 'CLINIC')
            AND status IN ('PENDING', 'ACCEPTED', 'DECLINED', 'WITHDRAWN', 'EXPIRED', 'SUPERSEDED')
            AND ((status = 'PENDING') = (resolved_at IS NULL)))");
        DB::statement("CREATE UNIQUE INDEX uq_open_reschedule_proposal ON appointment_reschedule_proposals (appointment_id) WHERE status = 'PENDING'");
        DB::statement("CREATE INDEX ix_reschedule_proposals_expiring ON appointment_reschedule_proposals (expires_at) WHERE status = 'PENDING'");
        Schema::table('appointments', fn (Blueprint $table) => $table->timestampTz('free_cancel_until')->nullable());
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE appointments DROP COLUMN IF EXISTS free_cancel_until');
        Schema::dropIfExists('appointment_reschedule_proposals');
    }
};
