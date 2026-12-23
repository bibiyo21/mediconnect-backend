<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-10c: money that arrives on a payment its payer had cancelled is refunded by the system. Who cancelled is stored on the payment, and the
 * new reason joins the automatic ones (no approver, one automatic refund per payment). Earlier payer cancels are read from the audit trail.
 */
return new class extends Migration
{
    private const BEFORE = "'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING'";

    private const AFTER = "'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER'";

    public function up(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->timestampTz('payer_cancel_requested_at')->nullable());
        DB::statement("UPDATE payments SET payer_cancel_requested_at = a.at
            FROM (SELECT subject_id, MIN(occurred_at) AS at FROM audit_logs WHERE action = 'payments.cancel_requested' AND subject_type = 'payment' GROUP BY subject_id) a
            WHERE a.subject_id = payments.id::text AND payments.status IN ('CANCELLED', 'EXPIRED', 'FAILED')");
        $this->automatic(self::AFTER);
    }

    /** Fails while such a refund exists: deleting financial records is not a rollback step. */
    public function down(): void
    {
        $this->automatic(self::BEFORE);
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('payer_cancel_requested_at'));
    }

    private function automatic(string $system): void
    {
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_values_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ('PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', {$system}, 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED')
            AND (amount > 0 OR (amount = 0 AND reason_code = 'SERVICE_ISSUE' AND reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND status IN ('REQUESTED', 'REJECTED')))
            AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ({$system}) OR (requested_by IS NULL AND approved_by IS NULL)))");
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_decision_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_decision_check CHECK (
            (reason_code IN ({$system}) OR status IN ('REQUESTED', 'REJECTED') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
            AND (status <> 'REJECTED' OR (rejected_by IS NOT NULL AND rejected_at IS NOT NULL AND approved_by IS NULL))
            AND (approved_by IS NULL OR requested_by IS NULL OR approved_by <> requested_by)
            AND (rejected_by IS NULL OR requested_by IS NULL OR rejected_by <> requested_by))");
        DB::statement('DROP INDEX uq_refunds_system');
        DB::statement("CREATE UNIQUE INDEX uq_refunds_system ON refunds (payment_id) WHERE reason_code IN ({$system})");
    }
};
