<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Booking fees increment 12: the backstop of 2027_01_19_060000 lets one booking be confirmed without its online money: one that was to pay
 * the reservation fee alone and whose whole fee a clinic manager waived (a STAFF row in reservation_fee_waivers). Nothing else changes, and
 * no existing row is checked: no STAFF row was written before this.
 */
return new class extends Migration
{
    private const WAIVED = <<<'SQL'
        IF EXISTS (
            SELECT 1 FROM reservation_fee_waivers w JOIN appointment_terms a ON a.appointment_id = w.appointment_id
             WHERE w.appointment_id = booking AND w.source = 'STAFF' AND a.payment_choice = 'RESERVATION_FEE' AND w.amount_waived = a.reservation_fee
        ) THEN
            RETURN NULL;
        END IF;
        SQL;

    public function up(): void
    {
        // Named to sort after reservation_fee_waivers_values_check, which PostgreSQL then still reports first for a row that breaks both.
        DB::statement("ALTER TABLE reservation_fee_waivers ADD CONSTRAINT reservation_fee_waivers_values_reason_check CHECK (
            source <> 'STAFF' OR reason_code IN ('FOLLOW_UP_VISIT', 'ONLINE_PAYMENT_NOT_POSSIBLE', 'CLINIC_ERROR', 'GOODWILL', 'OTHER'))");
        $this->backstop(self::WAIVED);
    }

    public function down(): void
    {
        // The old backstop would refuse every later change of status of a booking that was confirmed on a waiver.
        if (DB::table('reservation_fee_waivers')->where('source', 'STAFF')->exists()) {
            throw new RuntimeException('Cannot roll back: bookings were confirmed on a staff waiver.');
        }
        $this->backstop('');
        DB::statement('ALTER TABLE reservation_fee_waivers DROP CONSTRAINT IF EXISTS reservation_fee_waivers_values_reason_check');
    }

    /** The function of 2027_01_19_060000, with `$exception` before it looks for the captured money. */
    private function backstop(string $exception): void
    {
        DB::statement(str_replace('__EXCEPTION__', $exception, <<<'SQL'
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
                __EXCEPTION__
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
            SQL));
    }
};
