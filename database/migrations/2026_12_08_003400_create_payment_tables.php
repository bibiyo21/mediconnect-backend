<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments, webhooks, ledger and refund records (increment 6.2, database-schema.md §11). Additive only. Money is BIGINT minor units.
 * PostgreSQL enforces: one open payment per payable, one delivery per provider event, one capture per payment, one posting per refund,
 * balanced ledger entries at commit, and append-only money records. Commissions and payouts arrive later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('payable_type', 20);
            $table->uuid('payable_id');
            $table->foreignUuid('payer_user_id')->constrained('users')->restrictOnDelete();
            $table->string('provider', 20);
            $table->string('provider_payment_id', 100)->nullable();
            $table->string('method', 20);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->bigInteger('refunded_amount')->default(0);
            $table->string('status', 20);
            $table->timestampTz('expires_at');
            $table->timestampTz('paid_at')->nullable();
            $table->string('confirmed_via', 20)->nullable();
            $table->string('failure_code', 40)->nullable();
            $table->string('failure_message')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestampTz('last_verified_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->unique(['provider', 'provider_payment_id']);
            $table->index(['payable_type', 'payable_id']);
            // The only payable today (the CHECK below); drop when a second payable type arrives.
            $table->foreign('payable_id')->references('id')->on('appointments')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_values_check CHECK (
            payable_type = 'APPOINTMENT'
            AND method IN ('GCASH', 'MAYA', 'CARD_VISA', 'CARD_MASTERCARD')
            AND status IN ('INITIATED', 'PENDING', 'AUTHORIZED', 'PAID', 'FAILED', 'EXPIRED', 'CANCELLED', 'PARTIALLY_REFUNDED', 'REFUNDED')
            AND (confirmed_via IS NULL OR confirmed_via IN ('WEBHOOK', 'SERVER_VERIFY', 'RECONCILIATION'))
            AND amount > 0 AND currency ~ '^[A-Z]{3}$' AND refunded_amount >= 0 AND refunded_amount <= amount AND version >= 1)");
        DB::statement("CREATE UNIQUE INDEX uq_payments_one_open ON payments (payable_type, payable_id) WHERE status IN ('INITIATED', 'PENDING', 'AUTHORIZED')");
        DB::statement("CREATE INDEX ix_payments_open ON payments (last_verified_at, created_at) WHERE status IN ('INITIATED', 'PENDING', 'AUTHORIZED')");

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->smallInteger('attempt_no');
            $table->string('method', 20);
            $table->string('provider_attempt_id', 100)->nullable();
            $table->string('status', 20);
            $table->string('next_action_type', 10);
            $table->text('next_action_url')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['payment_id', 'attempt_no']);
        });

        Schema::create('payment_webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 20);
            $table->string('provider_event_id', 100)->nullable();
            $table->string('event_type', 60)->nullable();
            $table->boolean('signature_valid');
            $table->jsonb('payload');
            $table->timestampTz('received_at')->useCurrent();
            $table->string('processing_status', 10)->default('RECEIVED');
            $table->timestampTz('processed_at')->nullable();
            $table->string('processing_error')->nullable();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->index('payment_id');
        });
        DB::statement("ALTER TABLE payment_webhooks ADD CONSTRAINT payment_webhooks_values_check CHECK (
            processing_status IN ('RECEIVED', 'PROCESSED', 'IGNORED', 'FAILED') AND (NOT signature_valid OR provider_event_id IS NOT NULL))");
        // Only verified deliveries take the key: a forged request cannot block the genuine event of the same id.
        DB::statement('CREATE UNIQUE INDEX uq_payment_webhooks_event ON payment_webhooks (provider, provider_event_id) WHERE signature_valid');
        DB::statement("CREATE INDEX ix_payment_webhooks_unprocessed ON payment_webhooks (received_at) WHERE signature_valid AND processing_status IN ('RECEIVED', 'FAILED')");
        DB::statement('CREATE TRIGGER payment_webhooks_append_only BEFORE UPDATE OF id, provider, provider_event_id, event_type, signature_valid, payload, received_at OR DELETE
            ON payment_webhooks FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('payment_webhooks', 'DELETE, TRUNCATE');

        Schema::create('refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('reason_code', 30);
            $table->string('reason_note')->nullable();
            $table->string('status', 12);
            $table->string('provider_refund_id', 100)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('idempotency_key', 64)->nullable();
            // Set when the platform stops by itself (refused, unsendable or unconfirmed for too long): a person must reconcile it.
            $table->timestampTz('needs_review_at')->nullable();
            $table->timestampsTz();
            $table->index('payment_id');
        });
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_values_check CHECK (
            reason_code IN ('PATIENT_CANCELLATION', 'DOCTOR_CANCELLATION', 'LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING', 'SERVICE_ISSUE', 'ADMIN')
            AND status IN ('REQUESTED', 'APPROVED', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'REJECTED')
            AND amount > 0 AND currency ~ '^[A-Z]{3}$'
            AND (reason_code NOT IN ('LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING') OR (requested_by IS NULL AND approved_by IS NULL)))");
        // One automatic refund per payment, whatever its reason.
        DB::statement("CREATE UNIQUE INDEX uq_refunds_system ON refunds (payment_id) WHERE reason_code IN ('LATE_PAYMENT_SLOT_LOST', 'CAPTURE_ON_CANCELLED_BOOKING')");
        DB::statement('CREATE INDEX ix_refunds_needs_review ON refunds (needs_review_at) WHERE needs_review_at IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX uq_refunds_provider ON refunds (payment_id, provider_refund_id) WHERE provider_refund_id IS NOT NULL');
        DB::statement("CREATE INDEX ix_refunds_unsent ON refunds (updated_at) WHERE status IN ('APPROVED', 'PROCESSING')");

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('transaction_type', 20);
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->foreignUuid('refund_id')->nullable()->constrained('refunds')->restrictOnDelete();
            // doctor_payouts arrives with payouts; its foreign key is added then.
            $table->uuid('doctor_payout_id')->nullable();
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('provider_reference', 100)->nullable();
            $table->timestampTz('occurred_at');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('reverses_transaction_id')->nullable();
            $table->index('payment_id');
        });
        Schema::table('payment_transactions', fn (Blueprint $table) => $table->foreign('reverses_transaction_id')->references('id')->on('payment_transactions')->restrictOnDelete());
        DB::statement("ALTER TABLE payment_transactions ADD CONSTRAINT payment_transactions_values_check CHECK (
            transaction_type IN ('PAYMENT_CAPTURE', 'GATEWAY_FEE', 'COMMISSION', 'REFUND', 'PAYOUT', 'ADJUSTMENT', 'REVERSAL')
            AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
        DB::statement("CREATE UNIQUE INDEX uq_one_capture_per_payment ON payment_transactions (payment_id) WHERE transaction_type = 'PAYMENT_CAPTURE'");
        DB::statement("CREATE UNIQUE INDEX uq_one_posting_per_refund ON payment_transactions (refund_id) WHERE transaction_type = 'REFUND'");

        Schema::create('financial_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('payment_transaction_id')->constrained('payment_transactions')->restrictOnDelete();
            $table->string('account_type', 30);
            $table->string('account_owner_type', 10)->nullable();
            $table->uuid('account_owner_id')->nullable();
            $table->char('direction', 1);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->timestampTz('entry_at');
            $table->string('memo')->nullable();
            $table->index('payment_transaction_id');
            $table->index(['account_owner_type', 'account_owner_id', 'entry_at']);
        });
        DB::statement("ALTER TABLE financial_ledger ADD CONSTRAINT financial_ledger_values_check CHECK (
            account_type IN ('PATIENT_RECEIVABLE', 'GATEWAY_CLEARING', 'GATEWAY_FEE_EXPENSE', 'PLATFORM_COMMISSION', 'DOCTOR_PAYABLE', 'CLINIC_PAYABLE', 'REFUND_PAYABLE', 'PAYOUT_CLEARING', 'ADJUSTMENT')
            AND (account_owner_type IS NULL OR account_owner_type IN ('DOCTOR', 'CLINIC', 'PLATFORM'))
            AND direction IN ('D', 'C') AND amount > 0 AND currency ~ '^[A-Z]{3}$')");
        // At commit every transaction has debits and credits that both equal its amount, in its currency (so never zero or one line).
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION assert_ledger_balanced() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            DECLARE
                tx uuid;
            BEGIN
                IF TG_TABLE_NAME = 'payment_transactions' THEN
                    tx := NEW.id;
                ELSE
                    tx := NEW.payment_transaction_id;
                END IF;
                IF EXISTS (SELECT 1 FROM payment_transactions t LEFT JOIN financial_ledger l ON l.payment_transaction_id = t.id
                           WHERE t.id = tx
                           GROUP BY t.id, t.amount, t.currency
                           HAVING COALESCE(SUM(l.amount) FILTER (WHERE l.direction = 'D' AND l.currency = t.currency), 0) <> t.amount
                               OR COALESCE(SUM(l.amount) FILTER (WHERE l.direction = 'C' AND l.currency = t.currency), 0) <> t.amount
                               OR COUNT(*) FILTER (WHERE l.currency <> t.currency) > 0) THEN
                    RAISE EXCEPTION 'financial_ledger is not balanced for transaction %', tx USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END
            $$
        SQL);
        foreach (['payment_transactions', 'financial_ledger'] as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_balanced AFTER INSERT ON {$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_ledger_balanced()");
        }

        foreach (['payment_transactions', 'financial_ledger'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION forbid_mutation()");
            $this->revoke($table, 'UPDATE, DELETE, TRUNCATE');
        }
    }

    public function down(): void
    {
        foreach (['financial_ledger', 'payment_transactions', 'refunds', 'payment_webhooks', 'payment_attempts', 'payments'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS assert_ledger_balanced()');
    }

    private function revoke(string $table, string $privileges): void
    {
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement("REVOKE {$privileges} ON {$table} FROM \"".str_replace('"', '""', $appRole).'"');
        }
    }
};
