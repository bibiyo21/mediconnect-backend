<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Booking fees increment 10.
 *
 * - A refund reason PATIENT_NO_SHOW: what a missed visit returns under the accepted terms. Like a cancellation refund it is requested and
 *   then decided by Finance, and one payment has at most one refund among these reasons.
 * - A refund row is permanent (review book9 N-2): it cannot be deleted, and its payment, reason, amount and currency cannot be changed.
 *   The one exception is the entry made without a usable amount (0), which is filled in when the provider names it. The check is deferred:
 *   a transaction that did either cannot commit. TRUNCATE, which a row trigger does not see, was never granted to the application's user.
 *
 * No existing row is checked or changed. Run at a quiet time and repeat it if it gives up on a lock.
 */
return new class extends Migration
{
    private const SYSTEM = "'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER', 'BOOKING_NOT_APPROVED'";

    private const BEFORE = "'PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION'";

    private const AFTER = "'PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', 'PATIENT_NO_SHOW'";

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->reasons(self::AFTER);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION keep_refund_rows() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'A refund is never deleted' USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.id <> OLD.id OR NEW.payment_id <> OLD.payment_id OR NEW.reason_code <> OLD.reason_code THEN
                    RAISE EXCEPTION 'The payment and reason of a refund cannot change' USING ERRCODE = 'restrict_violation';
                END IF;
                IF (NEW.amount <> OLD.amount OR NEW.currency <> OLD.currency)
                    AND NOT (OLD.amount = 0 AND OLD.reason_code = 'SERVICE_ISSUE' AND OLD.reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH') THEN
                    RAISE EXCEPTION 'The amount of a refund cannot change' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('CREATE CONSTRAINT TRIGGER refunds_are_permanent AFTER UPDATE OR DELETE ON refunds DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION keep_refund_rows()');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('LOCK TABLE refunds IN ACCESS EXCLUSIVE MODE');
        // The code before this does not know the reason, and deleting financial records is not a rollback step.
        if (DB::table('refunds')->where('reason_code', 'PATIENT_NO_SHOW')->exists()) {
            throw new RuntimeException('Cannot roll back: refunds of missed visits exist.');
        }
        DB::statement('DROP TRIGGER IF EXISTS refunds_are_permanent ON refunds');
        DB::statement('DROP FUNCTION IF EXISTS keep_refund_rows()');
        $this->reasons(self::BEFORE);
    }

    /** The value check and the one-per-payment index of 2027_01_22_060000 with these requested reasons. */
    private function reasons(string $requested): void
    {
        $system = self::SYSTEM;
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_values_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ({$requested}, {$system}, 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED', 'CLOSED')
            AND (amount > 0 OR (amount = 0 AND reason_code = 'SERVICE_ISSUE' AND reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND status IN ('REQUESTED', 'REJECTED', 'CLOSED')))
            AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ({$system}) OR (requested_by IS NULL AND approved_by IS NULL))) NOT VALID");
        DB::statement('DROP INDEX uq_refunds_cancellation');
        DB::statement("CREATE UNIQUE INDEX uq_refunds_cancellation ON refunds (payment_id) WHERE reason_code IN ({$requested}, 'BOOKING_NOT_APPROVED')");
    }
};
