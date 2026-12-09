<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doctor payouts by manual bank transfer (D-08, docs/financial-ledger.md §6). Additive, except that the transaction-type CHECK of
 * payment_transactions gains PAYOUT_SETTLEMENT. PostgreSQL enforces: one active destination account per doctor and one active doctor per
 * account number (keyed hash), a payout never approved by its own creator, no payout with a state that lacks its approver, payer or
 * reference, no change to a payout's amount, payee or destination, no change once PAID or CANCELLED, one bank reference per payout, and
 * one reserve, one settlement and one release posting per payout. The amount a doctor may withdraw is derived from the ledger under a
 * row lock on the doctor (app code); nothing here stores a balance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('doctor_profile_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->string('method', 10);
            $table->string('bank_code', 20);
            $table->text('account_name_encrypted');
            $table->text('account_number_encrypted');
            // Keyed hash of bank code and number (blind index): finds the same account on two doctors without storing the number.
            $table->char('account_number_hash', 64);
            $table->char('account_last4', 4);
            $table->string('status', 10)->default('ACTIVE');
            $table->timestampTz('verified_at')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('retired_at')->nullable();
            $table->foreignUuid('retired_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['doctor_profile_id', 'created_at']);
        });
        DB::statement("ALTER TABLE payout_accounts ADD CONSTRAINT payout_accounts_values_check CHECK (
            method IN ('BANK', 'EWALLET') AND status IN ('ACTIVE', 'RETIRED') AND account_last4 ~ '^[0-9]{4}$'
            AND account_number_hash ~ '^[0-9a-f]{64}$' AND bank_code ~ '^[A-Z0-9_]{2,20}$'
            AND (status <> 'RETIRED' OR (retired_at IS NOT NULL AND retired_by IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX uq_payout_accounts_one_active_per_doctor ON payout_accounts (doctor_profile_id) WHERE status = 'ACTIVE'");
        DB::statement("CREATE UNIQUE INDEX uq_payout_accounts_active_number ON payout_accounts (account_number_hash) WHERE status = 'ACTIVE'");
        // The destination of a payout never changes: a new destination is a new row and retires the old one.
        DB::statement('CREATE TRIGGER payout_accounts_destination_fixed BEFORE UPDATE OF id, doctor_profile_id, method, bank_code, account_name_encrypted, account_number_encrypted, account_number_hash, account_last4, created_by, created_at OR DELETE
            ON payout_accounts FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('payout_accounts', 'DELETE, TRUNCATE');

        Schema::create('doctor_payouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('doctor_profile_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->foreignUuid('payout_account_id')->constrained('payout_accounts')->restrictOnDelete();
            $table->bigInteger('net_amount');
            $table->char('currency', 3);
            $table->string('status', 12)->default('DRAFT');
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('approval_note', 500)->nullable();
            $table->foreignUuid('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('paid_at')->nullable();
            // The bank's reference of the transfer Finance made by hand (D-08): free text from the bank, never an account number.
            $table->string('external_reference', 64)->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->index(['doctor_profile_id', 'created_at', 'id']);
            $table->index(['status', 'created_at', 'id']);
        });
        DB::statement("ALTER TABLE doctor_payouts ADD CONSTRAINT doctor_payouts_values_check CHECK (
            status IN ('DRAFT', 'APPROVED', 'PROCESSING', 'PAID', 'FAILED', 'CANCELLED')
            AND net_amount > 0 AND currency ~ '^[A-Z]{3}$' AND version >= 1)");
        // Maker-checker: nobody approves a payout they created, whatever the application does.
        DB::statement('ALTER TABLE doctor_payouts ADD CONSTRAINT doctor_payouts_maker_checker CHECK (approved_by IS NULL OR approved_by <> created_by)');
        DB::statement("ALTER TABLE doctor_payouts ADD CONSTRAINT doctor_payouts_state_check CHECK (
            (status NOT IN ('APPROVED', 'PROCESSING', 'PAID') OR (approved_by IS NOT NULL AND approved_at IS NOT NULL))
            AND (status <> 'PAID' OR (paid_by IS NOT NULL AND paid_at IS NOT NULL AND external_reference IS NOT NULL))
            AND (status <> 'CANCELLED' OR (cancelled_by IS NOT NULL AND cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL)))");
        DB::statement('CREATE UNIQUE INDEX uq_doctor_payouts_bank_reference ON doctor_payouts (external_reference) WHERE external_reference IS NOT NULL');
        DB::statement('CREATE TRIGGER doctor_payouts_terms_fixed BEFORE UPDATE OF id, doctor_profile_id, payout_account_id, net_amount, currency, created_by, created_at OR DELETE
            ON doctor_payouts FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_payout_reopen() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF OLD.status IN ('PAID', 'CANCELLED') THEN
                    RAISE EXCEPTION 'doctor_payouts % is final (%)', OLD.id, OLD.status USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$
        SQL);
        DB::statement('CREATE TRIGGER doctor_payouts_final BEFORE UPDATE ON doctor_payouts FOR EACH ROW EXECUTE FUNCTION forbid_payout_reopen()');
        $this->revoke('doctor_payouts', 'DELETE, TRUNCATE');

        // Ledger side: a reserve (PAYOUT), the transfer made (PAYOUT_SETTLEMENT) and a release of the reserve (REVERSAL), each once per payout.
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT payment_transactions_values_check');
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_values_check CHECK (
            transaction_type IN ('PAYMENT_CAPTURE', 'GATEWAY_FEE', 'COMMISSION', 'REFUND', 'PAYOUT', 'PAYOUT_SETTLEMENT', 'ADJUSTMENT', 'REVERSAL')
            AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_payout_check CHECK (
            (transaction_type NOT IN ('PAYOUT', 'PAYOUT_SETTLEMENT') OR (doctor_payout_id IS NOT NULL AND payment_id IS NULL AND refund_id IS NULL))
            AND (doctor_payout_id IS NULL OR transaction_type IN ('PAYOUT', 'PAYOUT_SETTLEMENT', 'REVERSAL')))");
        Schema::table('payment_transactions', fn (Blueprint $table) => $table->foreign('doctor_payout_id')->references('id')->on('doctor_payouts')->restrictOnDelete());
        DB::statement("CREATE UNIQUE INDEX uq_one_payout_reserve ON payment_transactions (doctor_payout_id) WHERE transaction_type = 'PAYOUT'");
        DB::statement("CREATE UNIQUE INDEX uq_one_payout_settlement ON payment_transactions (doctor_payout_id) WHERE transaction_type = 'PAYOUT_SETTLEMENT'");
        DB::statement("CREATE UNIQUE INDEX uq_one_payout_release ON payment_transactions (doctor_payout_id) WHERE transaction_type = 'REVERSAL' AND doctor_payout_id IS NOT NULL");
        DB::statement('CREATE INDEX ix_payment_transactions_payout ON payment_transactions (doctor_payout_id) WHERE doctor_payout_id IS NOT NULL');
    }

    /**
     * Development only: this drops `payout_accounts`, which holds encrypted destination accounts, when no payout exists yet. Once a payout
     * exists it refuses. Never roll this back on a database that holds real accounts; restore from a backup instead.
     */
    public function down(): void
    {
        // The ledger is append-only: once a payout has posted, rolling back would orphan the postings.
        if (Schema::hasTable('doctor_payouts') && DB::table('doctor_payouts')->exists()) {
            throw new RuntimeException('Refusing to roll back: payouts exist and their ledger postings cannot be removed.');
        }
        DB::statement('DROP INDEX IF EXISTS ix_payment_transactions_payout');
        DB::statement('DROP INDEX IF EXISTS uq_one_payout_release');
        DB::statement('DROP INDEX IF EXISTS uq_one_payout_settlement');
        DB::statement('DROP INDEX IF EXISTS uq_one_payout_reserve');
        Schema::table('payment_transactions', fn (Blueprint $table) => $table->dropForeign(['doctor_payout_id']));
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT IF EXISTS payment_transactions_payout_check');
        DB::statement('ALTER TABLE payment_transactions DROP CONSTRAINT payment_transactions_values_check');
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_values_check CHECK (
            transaction_type IN ('PAYMENT_CAPTURE', 'GATEWAY_FEE', 'COMMISSION', 'REFUND', 'PAYOUT', 'ADJUSTMENT', 'REVERSAL')
            AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
        Schema::dropIfExists('doctor_payouts');
        Schema::dropIfExists('payout_accounts');
        DB::statement('DROP FUNCTION IF EXISTS forbid_payout_reopen()');
    }

    private function revoke(string $table, string $privileges): void
    {
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement("REVOKE {$privileges} ON {$table} FROM \"".str_replace('"', '""', $appRole).'"');
        }
    }
};
