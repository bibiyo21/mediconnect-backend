<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review book8 A-3: things the app never does and direct SQL as its own database user still could. A payment keeps what it pays for, and,
 * for a booking with accepted terms, its amount and currency; terms to pay in full online ask all of it online and terms to pay at the clinic none; a cancelled booking stays cancelled
 * (only an expired one is revived by a late payment). No existing row is checked.
 *
 * On a live table: metadata changes only, no scan. The locks are taken up front in the order a booking takes them (appointments, then
 * terms, then payments), with a short lock_timeout: run it at a quiet time and repeat it if it gives up (review book8 A-4).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->lock();
        DB::statement("ALTER TABLE appointment_terms ADD CONSTRAINT appointment_terms_whole_choice_check CHECK (
            (payment_choice IS DISTINCT FROM 'FULL_ONLINE' OR online_due = total_due)
            AND (payment_choice IS DISTINCT FROM 'CLINIC' OR online_due = 0)) NOT VALID");
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_payment_retarget() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF ROW(OLD.payable_type, OLD.payable_id) IS DISTINCT FROM ROW(NEW.payable_type, NEW.payable_id) THEN
                    RAISE EXCEPTION 'What payment % is for cannot be changed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF ROW(OLD.amount, OLD.currency) IS DISTINCT FROM ROW(NEW.amount, NEW.currency)
                    AND EXISTS (SELECT 1 FROM appointment_terms WHERE appointment_id = OLD.payable_id) THEN
                    RAISE EXCEPTION 'The amount of payment % cannot be changed', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement(<<<'SQL'
            CREATE TRIGGER payments_keep_target BEFORE UPDATE OF payable_type, payable_id, amount, currency ON payments FOR EACH ROW
                EXECUTE FUNCTION forbid_payment_retarget()
            SQL);
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_leaving_cancelled() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Appointment % stays cancelled', OLD.id USING ERRCODE = 'check_violation';
            END
            $$
            SQL);
        // Deferred and named after appointments_online_money, which so still answers first where both refuse.
        DB::statement(<<<'SQL'
            CREATE CONSTRAINT TRIGGER appointments_stays_cancelled AFTER UPDATE OF status ON appointments DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
                WHEN (OLD.status = 'CANCELLED' AND NEW.status <> 'CANCELLED')
                EXECUTE FUNCTION forbid_leaving_cancelled()
            SQL);
    }

    public function down(): void
    {
        $this->lock();
        DB::statement('DROP TRIGGER IF EXISTS appointments_stays_cancelled ON appointments');
        DB::statement('DROP TRIGGER IF EXISTS payments_keep_target ON payments');
        DB::statement('DROP FUNCTION IF EXISTS forbid_leaving_cancelled(), forbid_payment_retarget()');
        DB::statement('ALTER TABLE appointment_terms DROP CONSTRAINT IF EXISTS appointment_terms_whole_choice_check');
    }

    private function lock(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('LOCK TABLE appointments IN SHARE ROW EXCLUSIVE MODE');
        DB::statement('LOCK TABLE appointment_terms IN ACCESS EXCLUSIVE MODE');
        DB::statement('LOCK TABLE payments IN SHARE ROW EXCLUSIVE MODE');
    }
};
