<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Commission rules (D-21, docs/database-schema.md §11) and the snapshot of the rule used on each captured payment. Additive.
 * PostgreSQL enforces: one rule at a time per scope and currency (no overlapping dates), a rate and amount in range, rule terms that
 * never change after insert (a new rate is a new row), and a snapshot that is written once and never changed. Seeds one PLATFORM rule at
 * 0 basis points with the platform bearing the gateway fee (owner 2026-12-09); no real rate exists yet and nothing writes rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_commissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('scope_type', 10);
            $table->uuid('scope_id')->nullable();
            $table->integer('rate_basis_points')->nullable();
            $table->bigInteger('fixed_amount')->nullable();
            $table->char('currency', 3)->default('PHP');
            $table->string('gateway_fee_bearer', 10);
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_until')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['scope_type', 'scope_id', 'effective_from']);
        });
        DB::statement("ALTER TABLE platform_commissions ADD CONSTRAINT platform_commissions_values_check CHECK (
            scope_type IN ('PLATFORM', 'CLINIC', 'DOCTOR', 'SERVICE')
            AND ((scope_type = 'PLATFORM') = (scope_id IS NULL))
            AND gateway_fee_bearer IN ('PLATFORM', 'DOCTOR', 'SHARED')
            AND (rate_basis_points IS NOT NULL OR fixed_amount IS NOT NULL)
            AND (rate_basis_points IS NULL OR rate_basis_points BETWEEN 0 AND 10000)
            AND (fixed_amount IS NULL OR fixed_amount >= 0)
            AND currency ~ '^[A-Z]{3}$'
            AND (effective_until IS NULL OR effective_until > effective_from))");
        // Two rules of one scope never apply at the same time, so "the rule in force" has exactly one answer per scope.
        DB::statement("ALTER TABLE platform_commissions ADD CONSTRAINT platform_commissions_no_overlap EXCLUDE USING gist (
            scope_type WITH =, (COALESCE(scope_id, '00000000-0000-0000-0000-000000000000'::uuid)) WITH =, currency WITH =,
            tstzrange(effective_from, effective_until, '[)') WITH &&)");
        // The terms never change. Ending a rule (effective_until) is the only update; a new rate is a new row.
        DB::statement('CREATE TRIGGER platform_commissions_terms_fixed BEFORE UPDATE OF id, scope_type, scope_id, rate_basis_points, fixed_amount, currency, gateway_fee_bearer, effective_from, created_by, created_at OR DELETE
            ON platform_commissions FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('platform_commissions', 'DELETE, TRUNCATE');

        // What was applied to one payment, written with its capture and never changed, even when the rules change later.
        Schema::create('payment_commission_snapshots', function (Blueprint $table) {
            $table->foreignUuid('payment_id')->primary()->constrained('payments')->restrictOnDelete();
            $table->foreignUuid('platform_commission_id')->nullable()->constrained('platform_commissions')->restrictOnDelete();
            $table->string('scope_type', 10)->nullable();
            $table->integer('rate_basis_points')->nullable();
            $table->bigInteger('fixed_amount')->nullable();
            $table->string('gateway_fee_bearer', 10);
            $table->bigInteger('captured_amount');
            $table->bigInteger('commission_amount');
            $table->char('currency', 3);
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE payment_commission_snapshots ADD CONSTRAINT payment_commission_snapshots_values_check CHECK (
            gateway_fee_bearer IN ('PLATFORM', 'DOCTOR', 'SHARED')
            AND captured_amount > 0 AND commission_amount >= 0 AND commission_amount <= captured_amount
            AND currency ~ '^[A-Z]{3}$')");
        DB::statement('CREATE TRIGGER payment_commission_snapshots_append_only BEFORE UPDATE OR DELETE ON payment_commission_snapshots FOR EACH ROW EXECUTE FUNCTION forbid_mutation()');
        $this->revoke('payment_commission_snapshots', 'UPDATE, DELETE, TRUNCATE');

        // One commission posting per payment, and one reversal of it per refund.
        DB::statement("CREATE UNIQUE INDEX uq_one_commission_per_payment ON payment_transactions (payment_id) WHERE transaction_type = 'COMMISSION'");
        DB::statement("CREATE UNIQUE INDEX uq_one_reversal_per_refund ON payment_transactions (refund_id) WHERE transaction_type = 'REVERSAL'");

        DB::table('platform_commissions')->insert([
            'id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'scope_id' => null, 'rate_basis_points' => 0,
            'fixed_amount' => null, 'currency' => 'PHP', 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2000-01-01 00:00:00+00',
        ]);
    }

    public function down(): void
    {
        // payment_transactions is append-only: COMMISSION postings cannot be removed, and without the snapshots a later refund would
        // release the whole amount from a payable that holds only the part after commission. Roll back only before a commission was posted.
        if (DB::table('payment_transactions')->where('transaction_type', 'COMMISSION')->exists()) {
            throw new RuntimeException('Cannot roll back platform commissions: COMMISSION postings exist in payment_transactions (append-only) and would be orphaned.');
        }
        DB::statement('DROP INDEX IF EXISTS uq_one_reversal_per_refund');
        DB::statement('DROP INDEX IF EXISTS uq_one_commission_per_payment');
        Schema::dropIfExists('payment_commission_snapshots');
        Schema::dropIfExists('platform_commissions');
    }

    private function revoke(string $table, string $privileges): void
    {
        $appRole = (string) config('database.connections.pgsql.username');
        if ($appRole !== '' && $appRole !== DB::connection()->getConfig('username')) {
            DB::statement("REVOKE {$privileges} ON {$table} FROM \"".str_replace('"', '""', $appRole).'"');
        }
    }
};
