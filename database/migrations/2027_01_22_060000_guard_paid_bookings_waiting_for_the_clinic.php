<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Booking fees increment 9: a booking paid online at a clinic that approves by hand waits for the clinic.
 *
 * - The backstop of 2027_01_19_060000 now also refuses PENDING_CONFIRMATION without the captured online money.
 * - A refund reason BOOKING_NOT_APPROVED: the booking ended without the clinic's approval (declined, unanswered or withdrawn) and all the
 *   money goes back by itself. It is one of the automatic reasons (nobody requests or approves it), and one payment has at most one refund
 *   among it and the cancellation reasons.
 *
 * No existing row is checked or changed: the new CHECKs only add a value. Run at a quiet time and repeat it if it gives up on a lock.
 */
return new class extends Migration
{
    private const SYSTEM = "'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'PAYMENT_CANCELLED_BY_PAYER'";

    private const CANCELLATION = "'PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION'";

    private const NOT_APPROVED = "'BOOKING_NOT_APPROVED'";

    private const CONFIRMED = "'CONFIRMED', 'CHECKED_IN', 'IN_PROGRESS', 'COMPLETED', 'INTERRUPTED', 'NO_SHOW'";

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        $this->refunds(self::SYSTEM.', '.self::NOT_APPROVED, self::CANCELLATION.', '.self::NOT_APPROVED);
        $this->backstop("'PENDING_CONFIRMATION', ".self::CONFIRMED);
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        // The code before this would never return such a booking's money, and deleting financial records is not a rollback step.
        if (DB::table('refunds')->where('reason_code', 'BOOKING_NOT_APPROVED')->exists()
            || DB::table('appointments as a')->join('appointment_terms as t', 't.appointment_id', '=', 'a.id')->where('a.status', 'PENDING_CONFIRMATION')->where('t.online_due', '>', 0)->exists()) {
            throw new RuntimeException('Cannot roll back: paid bookings are waiting for the clinic, or were refunded for not being approved.');
        }
        $this->backstop(self::CONFIRMED);
        $this->refunds(self::SYSTEM, self::CANCELLATION);
    }

    /** The constraints of 2027_01_03_060000, 2026_12_31_060000 and 2026_12_10_003600 with these lists. */
    private function refunds(string $automatic, string $oncePerPayment): void
    {
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_values_check');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ('.self::CANCELLATION.", {$automatic}, 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED', 'CLOSED')
            AND (amount > 0 OR (amount = 0 AND reason_code = 'SERVICE_ISSUE' AND reason_note IS NOT DISTINCT FROM 'AMOUNT_MISMATCH' AND status IN ('REQUESTED', 'REJECTED', 'CLOSED')))
            AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ({$automatic}) OR (requested_by IS NULL AND approved_by IS NULL))) NOT VALID");
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_decision_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_decision_check CHECK (
            (reason_code IN ({$automatic}) OR status IN ('REQUESTED', 'REJECTED') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
            AND (status <> 'REJECTED' OR (rejected_by IS NOT NULL AND rejected_at IS NOT NULL AND approved_by IS NULL))
            AND (approved_by IS NULL OR requested_by IS NULL OR approved_by <> requested_by)
            AND (rejected_by IS NULL OR requested_by IS NULL OR rejected_by <> requested_by)) NOT VALID");
        DB::statement('DROP INDEX uq_refunds_system');
        DB::statement("CREATE UNIQUE INDEX uq_refunds_system ON refunds (payment_id) WHERE reason_code IN ({$automatic})");
        DB::statement('DROP INDEX uq_refunds_cancellation');
        DB::statement("CREATE UNIQUE INDEX uq_refunds_cancellation ON refunds (payment_id) WHERE reason_code IN ({$oncePerPayment})");
    }

    /** The function of 2027_01_20_060000, checking the bookings in `$states`. */
    private function backstop(string $states): void
    {
        DB::statement(str_replace('__STATES__', $states, <<<'SQL'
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
                IF state NOT IN (__STATES__) THEN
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
                ) THEN
                    RAISE EXCEPTION 'The online money of appointment % is not captured', booking USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL));
    }
};
