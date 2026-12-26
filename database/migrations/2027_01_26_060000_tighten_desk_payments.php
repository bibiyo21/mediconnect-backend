<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review book13b B-4: the database refuses the desk rows the service never writes. A SELF_PAY record carries no commission, belongs to a
 * completed visit and is in the booking's currency; an HMO_FALLBACK record belongs to an HMO visit. Rows already there keep their meaning
 * and are only checked for the commission, which the application never charged. Additive; run at a quiet time, it gives up on a lock after
 * 3 s.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->values("AND (kind <> 'SELF_PAY' OR (shortfall_reason IS NULL AND amount_collected > 0 AND method IS NOT NULL AND commission_amount = 0))");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assert_desk_payments_within_due() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                due bigint;
                paid bigint;
                visit record;
            BEGIN
                IF NEW.kind = 'HMO_FALLBACK' THEN
                    PERFORM 1 FROM appointments WHERE id = NEW.appointment_id AND payer_type = 'HMO';
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Appointment % is not an HMO visit', NEW.appointment_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NULL;
                END IF;
                -- One insert at a time for a visit, so that two cannot each see only themselves. NO KEY: the foreign key's own lock stays free.
                SELECT status, currency INTO visit FROM appointments WHERE id = NEW.appointment_id FOR NO KEY UPDATE;
                IF visit.status IS DISTINCT FROM 'COMPLETED' THEN
                    RAISE EXCEPTION 'Appointment % is not completed', NEW.appointment_id USING ERRCODE = 'check_violation';
                END IF;
                IF visit.currency IS DISTINCT FROM NEW.currency THEN
                    RAISE EXCEPTION 'A desk payment of appointment % is not in its currency', NEW.appointment_id USING ERRCODE = 'check_violation';
                END IF;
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
        $this->trigger('');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->values("AND (kind <> 'SELF_PAY' OR (shortfall_reason IS NULL AND amount_collected > 0 AND method IS NOT NULL))");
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
        $this->trigger("WHEN (NEW.kind = 'SELF_PAY')");
    }

    private function trigger(string $when): void
    {
        DB::statement('DROP TRIGGER clinic_payments_within_due ON clinic_payments');
        DB::statement("CREATE CONSTRAINT TRIGGER clinic_payments_within_due AFTER INSERT ON clinic_payments
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW {$when} EXECUTE FUNCTION assert_desk_payments_within_due()");
    }

    /** The CHECK of 2027_01_25_060000, with the SELF_PAY rule given. */
    private function values(string $selfPay): void
    {
        DB::statement('ALTER TABLE clinic_payments DROP CONSTRAINT clinic_payments_values_check');
        DB::statement("ALTER TABLE clinic_payments ADD CONSTRAINT clinic_payments_values_check CHECK (
            amount_due > 0 AND amount_collected >= 0 AND amount_collected <= amount_due AND currency ~ '^[A-Z]{3}$'
            AND commission_amount >= 0 AND commission_amount <= amount_collected
            AND (shortfall_reason IS NULL OR shortfall_reason IN ('LEGAL_DISCOUNT', 'CLINIC_DISCOUNT', 'PARTIAL_PAYMENT', 'NOT_COLLECTED'))
            AND (voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)
            AND (void_reason IS NULL OR void_reason IN ('WRONG_AMOUNT', 'WRONG_VISIT', 'CLINIC_REFUNDED', 'OTHER'))
            AND (voided_by IS NULL OR voided_by <> recorded_by)
            AND kind IN ('HMO_FALLBACK', 'SELF_PAY') AND (method IS NULL OR method IN ('CASH', 'CARD', 'BANK_TRANSFER', 'OTHER'))
            AND (kind <> 'HMO_FALLBACK' OR ((shortfall_reason IS NOT NULL) = (amount_collected < amount_due)
                AND (shortfall_reason IS NULL OR (shortfall_reason = 'NOT_COLLECTED') = (amount_collected = 0))))
            {$selfPay})");
    }
};
