<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review book10 nit 3: two things the application never does and direct SQL as its database user still could, both deciding about money.
 *
 * - A refund is not inserted, nor an entry without an amount filled in, above the money the payment captured: the payment's amount once it
 *   is captured, or for a wrong amount set aside for Finance what suspense holds of it. A refund that still asks for money back
 *   (REQUESTED, APPROVED, PROCESSING, FAILED) also fits beside the others that do and what was returned already. The payment row is
 *   locked, so two writers cannot each see only themselves.
 * - Who asked for a refund cannot be emptied or changed once set: that person may not decide it. Checked at commit, with the other rules
 *   that keep a refund row.
 *
 * No existing row is checked or changed. Run at a quiet time and repeat it if it gives up on a lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assert_refund_within_captured() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                paid record;
                captured bigint := 0;
                asked bigint;
            BEGIN
                SELECT amount, currency, status, refunded_amount, failure_code INTO paid FROM payments WHERE id = NEW.payment_id FOR NO KEY UPDATE;
                IF NEW.reason_code = 'SERVICE_ISSUE' AND NEW.reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND paid.failure_code IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' THEN
                    SELECT COALESCE(SUM(CASE WHEN l.direction = 'C' THEN l.amount ELSE -l.amount END), 0) INTO captured
                      FROM financial_ledger l JOIN payment_transactions t ON t.id = l.payment_transaction_id
                     WHERE t.payment_id = NEW.payment_id AND l.account_type = 'ADJUSTMENT' AND l.currency = NEW.currency;
                ELSIF paid.status IN ('PAID', 'PARTIALLY_REFUNDED', 'REFUNDED') AND NEW.currency = paid.currency THEN
                    captured := paid.amount;
                END IF;
                IF NEW.amount > captured THEN
                    RAISE EXCEPTION 'A refund of payment % is above the money it captured', NEW.payment_id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED') THEN
                    SELECT COALESCE(SUM(amount), 0) INTO asked FROM refunds
                     WHERE payment_id = NEW.payment_id AND id <> NEW.id AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED');
                    IF NEW.amount + asked + paid.refunded_amount > captured THEN
                        RAISE EXCEPTION 'The refunds of payment % are together above the money it captured', NEW.payment_id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        // After the row, so that the one-per-payment indexes answer first; not deferred, so it answers at the write.
        DB::statement('CREATE TRIGGER refunds_within_captured AFTER INSERT ON refunds FOR EACH ROW EXECUTE FUNCTION assert_refund_within_captured()');
        // The one amount the row rules let change is that of an entry made without one; every other change is refused at commit.
        DB::statement('CREATE TRIGGER refunds_filled_within_captured AFTER UPDATE OF amount ON refunds FOR EACH ROW WHEN (OLD.amount = 0)
            EXECUTE FUNCTION assert_refund_within_captured()');
        $this->permanent("IF OLD.requested_by IS NOT NULL AND NEW.requested_by IS DISTINCT FROM OLD.requested_by THEN
                    RAISE EXCEPTION 'Who asked for a refund cannot change' USING ERRCODE = 'restrict_violation';
                END IF;");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('DROP TRIGGER IF EXISTS refunds_within_captured ON refunds');
        DB::statement('DROP TRIGGER IF EXISTS refunds_filled_within_captured ON refunds');
        DB::statement('DROP FUNCTION IF EXISTS assert_refund_within_captured()');
        $this->permanent('');
    }

    /** The function of 2027_01_28_060000, with the given rule added. */
    private function permanent(string $rule): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION keep_refund_rows() RETURNS trigger LANGUAGE plpgsql AS \$\$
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
                {$rule}
                RETURN NULL;
            END
            \$\$
            SQL);
    }
};
