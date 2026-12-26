<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Booking fees increment 14: a discount the law gives a senior citizen or a person with disability, taken off what a completed self-pay
 * visit still owes at the clinic. Not a payment: no money, no commission, no ledger posting, so it is a table of its own and every sum of
 * collected money stays what it was. It holds no ID number, name or health detail. PostgreSQL enforces: one live discount a visit, never
 * more than the visit still owes beside its live desk payments (direct SQL included), rows never deleted and only ever voided once, by
 * someone else. Additive; run at a quiet time, it gives up on a lock after 3 s.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        Schema::create('clinic_discounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('appointment_id')->constrained('appointments')->restrictOnDelete();
            $table->foreignUuid('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignUuid('clinic_location_id')->constrained('clinic_locations')->restrictOnDelete();
            $table->string('kind', 16);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 20)->nullable();
            // Finance's list, newest first.
            $table->index(['recorded_at', 'id']);
        });
        DB::statement("ALTER TABLE clinic_discounts ADD CONSTRAINT clinic_discounts_values_check CHECK (
            kind IN ('SENIOR_CITIZEN', 'PWD') AND amount > 0 AND currency ~ '^[A-Z]{3}$'
            AND (voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)
            AND (void_reason IS NULL OR void_reason IN ('WRONG_AMOUNT', 'WRONG_VISIT', 'OTHER'))
            AND (voided_by IS NULL OR voided_by <> recorded_by))");
        // Also answers the balance of a visit: its one live discount.
        DB::statement('CREATE UNIQUE INDEX uq_clinic_discounts_one_live ON clinic_discounts (appointment_id) WHERE voided_at IS NULL');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION allow_clinic_discount_void_only() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL
                    AND (to_jsonb(NEW) - '{voided_at,voided_by,void_reason}'::text[]) = (to_jsonb(OLD) - '{voided_at,voided_by,void_reason}'::text[]) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'clinic_discounts % can only be voided, once', OLD.id USING ERRCODE = '23514';
            END
            $$
            SQL);
        DB::statement('CREATE TRIGGER clinic_discounts_void_only BEFORE UPDATE OR DELETE ON clinic_discounts FOR EACH ROW EXECUTE FUNCTION allow_clinic_discount_void_only()');
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE DELETE, TRUNCATE ON clinic_discounts FROM "'.str_replace('"', '""', $appRole).'"');
        }
        $this->withinDue('+ (SELECT COALESCE(SUM(amount), 0) FROM clinic_discounts WHERE appointment_id = NEW.appointment_id AND voided_at IS NULL)');
        DB::statement('CREATE CONSTRAINT TRIGGER clinic_discounts_within_due AFTER INSERT ON clinic_discounts
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_desk_payments_within_due()');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '3s'");
        DB::statement('LOCK TABLE clinic_discounts IN ACCESS EXCLUSIVE MODE');
        // What a clinic recorded is not deleted by a rollback.
        if (DB::table('clinic_discounts')->exists()) {
            throw new RuntimeException('Cannot roll back: lawful discounts are recorded.');
        }
        $this->withinDue('');
        Schema::drop('clinic_discounts');
        DB::statement('DROP FUNCTION allow_clinic_discount_void_only()');
    }

    /** The function of 2027_01_26_060000, for both tables of a visit's desk records, with what else counts against the due. */
    private function withinDue(string $also): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION assert_desk_payments_within_due() RETURNS trigger LANGUAGE plpgsql AS \$\$
            DECLARE
                due bigint;
                paid bigint;
                visit record;
            BEGIN
                -- A discount's kind is never this one.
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
                SELECT COALESCE(SUM(amount_collected), 0) {$also} INTO paid FROM clinic_payments
                 WHERE appointment_id = NEW.appointment_id AND kind = 'SELF_PAY' AND voided_at IS NULL;
                IF due IS NULL OR paid > due THEN
                    RAISE EXCEPTION 'The desk payments of appointment % are more than is due at the clinic', NEW.appointment_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            \$\$
            SQL);
    }
};
