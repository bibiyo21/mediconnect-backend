<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The backstop of booking fees increment 8: a booking whose accepted terms ask for money online is never CONFIRMED, or anything after it,
 * before that money is captured, whoever writes the row. Checked at commit, because the application confirms the appointment and records
 * the capture in one transaction. A booking with no terms row, or with nothing due online (HMO, free, pay at clinic), is not touched.
 *
 * "Captured" means a PAYMENT_CAPTURE of at least `online_due` credited to the doctor: money booked for return (late, wrong amount) does
 * not count. A later refund keeps that line, so a booking that was confirmed stays writable. No new index: payments (payable_type,
 * payable_id), payment_transactions (payment_id) and financial_ledger (payment_transaction_id) serve the lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        // No existing row uses RESERVATION_FEE: nothing offered it before this migration.
        DB::statement("ALTER TABLE appointment_terms ADD CONSTRAINT appointment_terms_reservation_fee_check CHECK (
            payment_choice <> 'RESERVATION_FEE' OR (deductible AND reservation_fee > 0 AND online_due = reservation_fee))");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assert_online_money_captured() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                booking uuid;
                state text;
                due bigint;
                money char(3);
            BEGIN
                IF TG_TABLE_NAME = 'appointments' THEN
                    booking := NEW.id;
                    state := NEW.status;
                ELSE
                    booking := NEW.appointment_id;
                    SELECT status INTO state FROM appointments WHERE id = booking;
                END IF;
                IF state NOT IN ('CONFIRMED', 'CHECKED_IN', 'IN_PROGRESS', 'COMPLETED', 'INTERRUPTED', 'NO_SHOW') THEN
                    RETURN NULL;
                END IF;
                SELECT online_due, currency INTO due, money FROM appointment_terms WHERE appointment_id = booking;
                IF due IS NULL OR due = 0 THEN
                    RETURN NULL;
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM payments p
                      JOIN payment_transactions t ON t.payment_id = p.id AND t.transaction_type = 'PAYMENT_CAPTURE' AND t.currency = money AND t.amount >= due
                      JOIN financial_ledger l ON l.payment_transaction_id = t.id AND l.account_type = 'DOCTOR_PAYABLE' AND l.direction = 'C' AND l.amount >= due
                     WHERE p.payable_type = 'APPOINTMENT' AND p.payable_id = booking
                ) THEN
                    RAISE EXCEPTION 'The online money of appointment % is not captured', booking USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('CREATE CONSTRAINT TRIGGER appointments_online_money AFTER INSERT OR UPDATE OF status ON appointments
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_online_money_captured()');
        // Terms are append-only, so an insert is the only write that can ask for money of a booking already confirmed.
        DB::statement('CREATE CONSTRAINT TRIGGER appointment_terms_online_money AFTER INSERT ON appointment_terms
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_online_money_captured()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS appointment_terms_online_money ON appointment_terms');
        DB::statement('DROP TRIGGER IF EXISTS appointments_online_money ON appointments');
        DB::statement('DROP FUNCTION IF EXISTS assert_online_money_captured()');
        DB::statement('ALTER TABLE appointment_terms DROP CONSTRAINT IF EXISTS appointment_terms_reservation_fee_check');
    }
};
