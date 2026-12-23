<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-10e and D-10f (owner, 2026-12-23). Two people settle what one approval cannot: closing an entry without a usable amount, sending a
 * refused return again, or recording a return made another way. A request and its decision are one `refund_actions` row; PostgreSQL
 * keeps one pending request per refund, two different people on an approval, and a proof on a manual return. Additive; the refund
 * CHECK is widened for CLOSED and the ledger gets the account a manual return leaves from.
 */
return new class extends Migration
{
    private const SYSTEM = "'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER'";

    private const ACCOUNTS = "'PATIENT_RECEIVABLE', 'GATEWAY_CLEARING', 'GATEWAY_FEE_EXPENSE', 'PLATFORM_COMMISSION', 'DOCTOR_PAYABLE', 'CLINIC_PAYABLE', 'REFUND_PAYABLE', 'PAYOUT_CLEARING', 'ADJUSTMENT', 'COMMISSION_RECEIVABLE'";

    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->smallInteger('send_attempt')->default(1);
            $table->timestampTz('resent_at')->nullable();
            $table->timestampTz('returned_manually_at')->nullable();
        });
        $this->refundValues("'REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED', 'CLOSED'", "'REQUESTED', 'REJECTED', 'CLOSED'");
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_finance_check CHECK (
            send_attempt >= 1 AND (status <> 'CLOSED' OR amount = 0) AND (returned_manually_at IS NULL OR status = 'SUCCEEDED'))");
        DB::statement('CREATE INDEX ix_refunds_returned_manually ON refunds (returned_manually_at) WHERE returned_manually_at IS NOT NULL');

        Schema::create('refund_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('refund_id')->constrained('refunds')->restrictOnDelete();
            $table->string('action', 20);
            $table->string('status', 10)->default('PENDING');
            $table->string('reason', 500);
            $table->string('method', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->date('returned_on')->nullable();
            $table->string('proof_path', 200)->nullable();
            $table->string('proof_mime', 100)->nullable();
            $table->integer('proof_size')->nullable();
            $table->string('proof_scan_status', 20)->nullable();
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            // Null on a request the system turned down because the provider's answer overtook it.
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestampsTz();
            $table->index(['refund_id', 'created_at']);
        });
        DB::statement("ALTER TABLE refund_actions ADD CONSTRAINT refund_actions_values_check CHECK (
            action IN ('CLOSE', 'RESEND', 'MANUAL_RETURN') AND status IN ('PENDING', 'APPROVED', 'REJECTED')
            AND (status = 'PENDING') = (decided_at IS NULL)
            AND (status <> 'APPROVED' OR (decided_by IS NOT NULL AND decided_by <> requested_by))
            AND (action <> 'MANUAL_RETURN' OR (method IS NOT NULL AND method IN ('BANK_TRANSFER', 'E_WALLET', 'CASH', 'CHECK', 'OTHER')
                AND reference IS NOT NULL AND returned_on IS NOT NULL AND proof_path IS NOT NULL
                AND proof_scan_status IS NOT NULL AND proof_scan_status IN ('PENDING_SCAN', 'CLEAN', 'QUARANTINED', 'SCAN_FAILED'))))");
        DB::statement("CREATE UNIQUE INDEX uq_refund_actions_pending ON refund_actions (refund_id) WHERE status = 'PENDING'");
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE DELETE, TRUNCATE ON refund_actions FROM "'.str_replace('"', '""', $appRole).'"');
        }

        $this->accounts(self::ACCOUNTS.", 'MANUAL_RETURN_CLEARING'");
    }

    /** Fails while a closed entry or a manual return exists: deleting financial records is not a rollback step. */
    public function down(): void
    {
        $this->accounts(self::ACCOUNTS);
        $this->refundValues("'REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED'", "'REQUESTED', 'REJECTED'");
        Schema::dropIfExists('refund_actions');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_finance_check');
        DB::statement('DROP INDEX ix_refunds_returned_manually');
        Schema::table('refunds', fn (Blueprint $table) => $table->dropColumn(['send_attempt', 'resent_at', 'returned_manually_at']));
    }

    private function refundValues(string $statuses, string $zeroStatuses): void
    {
        $system = self::SYSTEM;
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_values_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ('PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', {$system}, 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ({$statuses})
            AND (amount > 0 OR (amount = 0 AND reason_code = 'SERVICE_ISSUE' AND reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND status IN ({$zeroStatuses})))
            AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ({$system}) OR (requested_by IS NULL AND approved_by IS NULL)))");
    }

    private function accounts(string $accounts): void
    {
        DB::statement('ALTER TABLE financial_ledger DROP CONSTRAINT financial_ledger_values_check');
        DB::statement("ALTER TABLE financial_ledger ADD CONSTRAINT financial_ledger_values_check CHECK (
            account_type IN ({$accounts})
            AND (account_owner_type IS NULL OR account_owner_type IN ('DOCTOR', 'CLINIC', 'PLATFORM'))
            AND direction IN ('D', 'C') AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
    }
};
