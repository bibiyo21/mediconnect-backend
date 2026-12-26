<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Booking fees increment 13: what the patient paid at the desk for a self-pay visit. `clinic_payments` gains `kind`, `method` and
 * `reference`; every existing row is an HMO_FALLBACK record and keeps its meaning and rules (7C: one live record a visit). A SELF_PAY
 * record is one part-payment: no shortfall reason, something collected, a method, and at commit the live ones of a visit never add up to
 * more than the accepted terms leave for the clinic, direct SQL included. Additive; run at a quiet time, it gives up on a lock after 3 s.
 */
return new class extends Migration
{
    private const METHODS = "'CASH', 'CARD', 'BANK_TRANSFER', 'OTHER'";

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement("ALTER TABLE clinic_payments ADD COLUMN kind varchar(12) NOT NULL DEFAULT 'HMO_FALLBACK', ADD COLUMN method varchar(16), ADD COLUMN reference varchar(64)");
        $this->values("
            AND kind IN ('HMO_FALLBACK', 'SELF_PAY') AND (method IS NULL OR method IN (".self::METHODS."))
            AND (kind <> 'HMO_FALLBACK' OR ((shortfall_reason IS NOT NULL) = (amount_collected < amount_due)
                AND (shortfall_reason IS NULL OR (shortfall_reason = 'NOT_COLLECTED') = (amount_collected = 0))))
            AND (kind <> 'SELF_PAY' OR (shortfall_reason IS NULL AND amount_collected > 0 AND method IS NOT NULL))");
        DB::statement('DROP INDEX uq_clinic_payments_one_live');
        DB::statement("CREATE UNIQUE INDEX uq_clinic_payments_one_live ON clinic_payments (appointment_id) WHERE voided_at IS NULL AND kind = 'HMO_FALLBACK'");
        // The balance of a visit and the check above: its live records, however many part-payments.
        DB::statement('CREATE INDEX clinic_payments_live_by_appointment ON clinic_payments (appointment_id) WHERE voided_at IS NULL');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assert_desk_payments_within_due() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                due bigint;
                paid bigint;
            BEGIN
                -- One insert at a time for a visit, so that two cannot each see only themselves. NO KEY: the foreign key's own lock stays free.
                PERFORM 1 FROM appointments WHERE id = NEW.appointment_id FOR NO KEY UPDATE;
                SELECT t.total_due - CASE WHEN EXISTS (SELECT 1 FROM reservation_fee_waivers w WHERE w.appointment_id = a.id AND w.source = 'STAFF')
                        THEN 0 ELSE t.online_due END INTO due
                  FROM appointments a JOIN appointment_terms t ON t.appointment_id = a.id
                 WHERE a.id = NEW.appointment_id AND a.payer_type = 'SELF_PAY';
                SELECT COALESCE(SUM(amount_collected), 0) INTO paid FROM clinic_payments
                 WHERE appointment_id = NEW.appointment_id AND kind = 'SELF_PAY' AND voided_at IS NULL;
                IF due IS NULL OR paid > due THEN
                    RAISE EXCEPTION 'The desk payments of appointment % are more than is due at the clinic', NEW.appointment_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        DB::statement("CREATE CONSTRAINT TRIGGER clinic_payments_within_due AFTER INSERT ON clinic_payments
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.kind = 'SELF_PAY') EXECUTE FUNCTION assert_desk_payments_within_due()");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        // Held before looking, so that a record committed while this waits is seen and not lost with its columns (review book13b N-1).
        DB::statement('LOCK TABLE clinic_payments IN ACCESS EXCLUSIVE MODE');
        // Dropping the columns would lose what a clinic recorded, and financial records are not deleted by a rollback.
        if (DB::table('clinic_payments')->where('kind', 'SELF_PAY')->orWhereNotNull('method')->orWhereNotNull('reference')->exists()) {
            throw new RuntimeException('Cannot roll back: desk payments with a method are recorded.');
        }
        DB::statement('DROP TRIGGER clinic_payments_within_due ON clinic_payments');
        DB::statement('DROP FUNCTION assert_desk_payments_within_due()');
        DB::statement('DROP INDEX clinic_payments_live_by_appointment');
        DB::statement('DROP INDEX uq_clinic_payments_one_live');
        DB::statement('CREATE UNIQUE INDEX uq_clinic_payments_one_live ON clinic_payments (appointment_id) WHERE voided_at IS NULL');
        $this->values('
            AND (shortfall_reason IS NOT NULL) = (amount_collected < amount_due)
            AND (shortfall_reason IS NULL OR (shortfall_reason = \'NOT_COLLECTED\') = (amount_collected = 0))');
        DB::statement('ALTER TABLE clinic_payments DROP COLUMN kind, DROP COLUMN method, DROP COLUMN reference');
    }

    /** The CHECK of 2026_12_25_060000, with the rules that differ by kind given. */
    private function values(string $byKind): void
    {
        DB::statement('ALTER TABLE clinic_payments DROP CONSTRAINT clinic_payments_values_check');
        DB::statement("ALTER TABLE clinic_payments ADD CONSTRAINT clinic_payments_values_check CHECK (
            amount_due > 0 AND amount_collected >= 0 AND amount_collected <= amount_due AND currency ~ '^[A-Z]{3}$'
            AND commission_amount >= 0 AND commission_amount <= amount_collected
            AND (shortfall_reason IS NULL OR shortfall_reason IN ('LEGAL_DISCOUNT', 'CLINIC_DISCOUNT', 'PARTIAL_PAYMENT', 'NOT_COLLECTED'))
            AND (voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)
            AND (void_reason IS NULL OR void_reason IN ('WRONG_AMOUNT', 'WRONG_VISIT', 'CLINIC_REFUNDED', 'OTHER'))
            AND (voided_by IS NULL OR voided_by <> recorded_by) {$byKind})");
    }
};
