<?php

use App\Modules\Appointments\Contracts\CancellationRefunds;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancellation refunds decided by staff, and the replay authority of idempotency keys (security.md L-2). Additive. PostgreSQL enforces:
 * one cancellation refund per payment, no refund of a person's reason past REQUESTED without an approver, and nobody approving or
 * rejecting their own request. Entitlements recorded before this change get their REQUESTED row here; no money moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idempotency_keys', fn (Blueprint $table) => $table->string('authority_hash', 64)->nullable());
        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignUuid('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('rejected_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->index(['status', 'created_at', 'id']);
        });
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_decision_check CHECK (
            (reason_code IN ('LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING') OR status IN ('REQUESTED', 'REJECTED') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
            AND (status <> 'REJECTED' OR (rejected_by IS NOT NULL AND rejected_at IS NOT NULL AND approved_by IS NULL))
            AND (approved_by IS NULL OR requested_by IS NULL OR approved_by <> requested_by)
            AND (rejected_by IS NULL OR requested_by IS NULL OR rejected_by <> requested_by))");
        DB::statement("CREATE UNIQUE INDEX uq_refunds_cancellation ON refunds (payment_id) WHERE reason_code IN ('PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION')");
        DB::statement("CREATE UNIQUE INDEX uq_one_adjustment_per_refund ON payment_transactions (refund_id) WHERE transaction_type = 'ADJUSTMENT'");

        app(CancellationRefunds::class)->openMissing();
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS uq_one_adjustment_per_refund');
        DB::statement('DROP INDEX IF EXISTS uq_refunds_cancellation');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT IF EXISTS refunds_decision_check');
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at', 'id']);
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['rejected_at', 'decision_note']);
        });
        Schema::table('idempotency_keys', fn (Blueprint $table) => $table->dropColumn('authority_hash'));
    }
};
