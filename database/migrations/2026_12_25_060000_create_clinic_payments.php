<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money a clinic says the patient paid at its desk for an HMO visit the HMO did not cover, and the commission the clinic owes on it (7C,
 * HAG-93). Not the `payments` table: that is money the gateway holds, and this money never reached the platform. PostgreSQL enforces: one
 * live record per visit, amounts within the fee, a reason exactly when less was collected, rows never deleted and only ever voided once,
 * one COMMISSION and one REVERSAL posting per record. Additive, except two CHECKs of the ledger that gain the new cases.
 */
return new class extends Migration
{
    private const LEDGER_ACCOUNTS = "'PATIENT_RECEIVABLE', 'GATEWAY_CLEARING', 'GATEWAY_FEE_EXPENSE', 'PLATFORM_COMMISSION', 'DOCTOR_PAYABLE', 'CLINIC_PAYABLE', 'REFUND_PAYABLE', 'PAYOUT_CLEARING', 'ADJUSTMENT'";

    public function up(): void
    {
        Schema::create('clinic_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('appointment_id')->constrained('appointments')->restrictOnDelete();
            $table->foreignUuid('clinic_id')->constrained('clinics')->restrictOnDelete();
            $table->foreignUuid('clinic_location_id')->constrained('clinic_locations')->restrictOnDelete();
            $table->foreignUuid('doctor_profile_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->bigInteger('amount_due');
            $table->bigInteger('amount_collected');
            $table->char('currency', 3);
            $table->string('shortfall_reason', 20)->nullable();
            // The commission rule used, as it was: later rate changes never alter a record.
            $table->foreignUuid('platform_commission_id')->nullable()->constrained('platform_commissions')->restrictOnDelete();
            $table->string('scope_type', 10)->nullable();
            $table->integer('rate_basis_points')->nullable();
            $table->bigInteger('fixed_amount')->nullable();
            $table->bigInteger('commission_amount');
            $table->timestampTz('visit_completed_at');
            $table->foreignUuid('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 20)->nullable();
            $table->index(['clinic_id', 'recorded_at', 'id']);
            $table->index(['recorded_at', 'id']);
        });
        DB::statement("ALTER TABLE clinic_payments ADD CONSTRAINT clinic_payments_values_check CHECK (
            amount_due > 0 AND amount_collected >= 0 AND amount_collected <= amount_due AND currency ~ '^[A-Z]{3}$'
            AND commission_amount >= 0 AND commission_amount <= amount_collected
            AND (shortfall_reason IS NOT NULL) = (amount_collected < amount_due)
            AND (shortfall_reason IS NULL OR shortfall_reason IN ('LEGAL_DISCOUNT', 'CLINIC_DISCOUNT', 'PARTIAL_PAYMENT', 'NOT_COLLECTED'))
            AND (shortfall_reason IS NULL OR (shortfall_reason = 'NOT_COLLECTED') = (amount_collected = 0))
            AND (voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)
            AND (void_reason IS NULL OR void_reason IN ('WRONG_AMOUNT', 'WRONG_VISIT', 'CLINIC_REFUNDED', 'OTHER'))
            AND (voided_by IS NULL OR voided_by <> recorded_by))");
        DB::statement('CREATE UNIQUE INDEX uq_clinic_payments_one_live ON clinic_payments (appointment_id) WHERE voided_at IS NULL');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION allow_clinic_payment_void_only() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.voided_at IS NULL AND NEW.voided_at IS NOT NULL
                    AND (to_jsonb(NEW) - '{voided_at,voided_by,void_reason}'::text[]) = (to_jsonb(OLD) - '{voided_at,voided_by,void_reason}'::text[]) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'clinic_payments % can only be voided, once', OLD.id USING ERRCODE = '23514';
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER clinic_payments_void_only BEFORE UPDATE OR DELETE ON clinic_payments FOR EACH ROW EXECUTE FUNCTION allow_clinic_payment_void_only()');
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement('REVOKE DELETE, TRUNCATE ON clinic_payments FROM "'.str_replace('"', '""', $appRole).'"');
        }

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->foreignUuid('clinic_payment_id')->nullable()->constrained('clinic_payments')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_clinic_payment_check CHECK (
            (transaction_type <> 'COMMISSION' OR (payment_id IS NULL) <> (clinic_payment_id IS NULL))
            AND (clinic_payment_id IS NULL OR (transaction_type IN ('COMMISSION', 'REVERSAL') AND payment_id IS NULL AND refund_id IS NULL AND doctor_payout_id IS NULL)))");
        DB::statement("CREATE UNIQUE INDEX uq_one_commission_per_clinic_payment ON payment_transactions (clinic_payment_id) WHERE transaction_type = 'COMMISSION'");
        DB::statement("CREATE UNIQUE INDEX uq_one_reversal_per_clinic_payment ON payment_transactions (clinic_payment_id) WHERE transaction_type = 'REVERSAL'");
        $this->ledgerAccounts(self::LEDGER_ACCOUNTS.", 'COMMISSION_RECEIVABLE'");
    }

    public function down(): void
    {
        // The ledger is append-only: once a record has posted, rolling back would orphan the postings.
        if (DB::table('clinic_payments')->exists()) {
            throw new RuntimeException('Refusing to roll back: clinic payments exist and their ledger postings cannot be removed.');
        }
        $this->ledgerAccounts(self::LEDGER_ACCOUNTS);
        DB::statement('DROP INDEX IF EXISTS uq_one_reversal_per_clinic_payment');
        DB::statement('DROP INDEX IF EXISTS uq_one_commission_per_clinic_payment');
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT IF EXISTS payment_transactions_clinic_payment_check');
        Schema::table('payment_transactions', fn (Blueprint $table) => $table->dropConstrainedForeignId('clinic_payment_id'));
        Schema::dropIfExists('clinic_payments');
        DB::statement('DROP FUNCTION IF EXISTS allow_clinic_payment_void_only()');
    }

    private function ledgerAccounts(string $accounts): void
    {
        DB::statement('ALTER TABLE financial_ledger DROP CONSTRAINT financial_ledger_values_check');
        DB::statement("ALTER TABLE financial_ledger ADD CONSTRAINT financial_ledger_values_check CHECK (
            account_type IN ({$accounts})
            AND (account_owner_type IS NULL OR account_owner_type IN ('DOCTOR', 'CLINIC', 'PLATFORM'))
            AND direction IN ('D', 'C') AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
    }
};
