<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review 6P-1 m-2: a provider that reports "paid" with no usable amount must still show in Finance's queue. Only that entry may be zero,
 * and it can never be approved or sent: its status stays REQUESTED or REJECTED. Every existing row already satisfies the new CHECK.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replace("(amount > 0 OR (amount = 0 AND reason_code = 'SERVICE_ISSUE' AND reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND status IN ('REQUESTED', 'REJECTED')))");
    }

    /** Fails while a zero entry exists: deleting financial records is not a rollback step. */
    public function down(): void
    {
        $this->replace('amount > 0');
    }

    private function replace(string $amount): void
    {
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_values_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ('PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', 'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED')
            AND {$amount} AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ('LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING') OR (requested_by IS NULL AND approved_by IS NULL)))");
    }
};
