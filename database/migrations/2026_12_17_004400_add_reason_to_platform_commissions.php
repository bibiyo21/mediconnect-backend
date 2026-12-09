<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Commission rule administration: a rule now records why it was set. Additive and nullable (the seeded rule has none). The terms trigger is
 * recreated so `reason` is as fixed as the other terms; ending a rule (effective_until) is still the only update.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE platform_commissions ADD COLUMN reason VARCHAR(500) NULL');
        $this->terms('id, scope_type, scope_id, rate_basis_points, fixed_amount, currency, gateway_fee_bearer, effective_from, created_by, created_at, reason');
    }

    public function down(): void
    {
        $this->terms('id, scope_type, scope_id, rate_basis_points, fixed_amount, currency, gateway_fee_bearer, effective_from, created_by, created_at');
        DB::statement('ALTER TABLE platform_commissions DROP COLUMN reason');
    }

    private function terms(string $columns): void
    {
        DB::statement('DROP TRIGGER IF EXISTS platform_commissions_terms_fixed ON platform_commissions');
        DB::statement("CREATE TRIGGER platform_commissions_terms_fixed BEFORE UPDATE OF {$columns} OR DELETE
            ON platform_commissions FOR EACH ROW EXECUTE FUNCTION forbid_mutation()");
    }
};
