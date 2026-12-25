<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Review book9 B-4: money that goes back because the clinic did not approve the booking (BOOKING_NOT_APPROVED) no longer counts for
 * confirming it, so direct SQL cannot bring back an unanswered booking that was already refunded. Only the backstop function of
 * 2027_01_22_060000 is replaced; no existing row is checked or changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->backstop("AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id AND r.reason_code = 'BOOKING_NOT_APPROVED')");
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->backstop('');
    }

    /** The function of 2027_01_22_060000, with `$stillThere` added to the payments that count. */
    private function backstop(string $stillThere): void
    {
        DB::statement(str_replace('__STILL_THERE__', $stillThere, <<<'SQL'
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
                IF state NOT IN ('PENDING_CONFIRMATION', 'CONFIRMED', 'CHECKED_IN', 'IN_PROGRESS', 'COMPLETED', 'INTERRUPTED', 'NO_SHOW') THEN
                    RETURN NULL;
                END IF;
                SELECT online_due, currency INTO due, money FROM appointment_terms WHERE appointment_id = booking;
                IF due IS NULL OR due = 0 THEN
                    RETURN NULL;
                END IF;
                IF EXISTS (
                    SELECT 1 FROM reservation_fee_waivers w JOIN appointment_terms a ON a.appointment_id = w.appointment_id
                     WHERE w.appointment_id = booking AND w.source = 'STAFF' AND a.payment_choice = 'RESERVATION_FEE' AND w.amount_waived = a.reservation_fee
                ) THEN
                    RETURN NULL;
                END IF;
                IF NOT EXISTS (
                    SELECT 1 FROM payments p
                      JOIN payment_transactions t ON t.payment_id = p.id AND t.transaction_type = 'PAYMENT_CAPTURE' AND t.currency = money AND t.amount >= due
                      JOIN financial_ledger l ON l.payment_transaction_id = t.id AND l.account_type = 'DOCTOR_PAYABLE' AND l.direction = 'C' AND l.amount >= due
                     WHERE p.payable_type = 'APPOINTMENT' AND p.payable_id = booking
                       __STILL_THERE__
                ) THEN
                    RAISE EXCEPTION 'The online money of appointment % is not captured', booking USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL));
    }
};
