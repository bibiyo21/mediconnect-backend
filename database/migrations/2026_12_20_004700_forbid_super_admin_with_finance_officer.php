<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * sec-financegrant M-2 (owner decision 2026-12-09: SUPER_ADMIN does not move payout money): one account may not hold SUPER_ADMIN together with
 * FINANCE_OFFICER, or roles.manage and payouts.process would sit in one account. Extends the D-32 guard (ADMIN vs SUPER_ADMIN/MEDICAL_ADMIN)
 * in the same trigger function, so every path (API, seeders, tinker) is covered and the per-user advisory lock serialises both rules.
 * Refuses to run while an account already holds both: that account must lose one of them first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $both = DB::table('model_has_roles as a')
            ->join('roles as ra', 'ra.id', '=', 'a.role_id')
            ->join('model_has_roles as b', fn ($j) => $j->on('b.model_id', '=', 'a.model_id')->on('b.model_type', '=', 'a.model_type'))
            ->join('roles as rb', 'rb.id', '=', 'b.role_id')
            ->where('ra.name', 'SUPER_ADMIN')->where('rb.name', 'FINANCE_OFFICER')->count();
        if ($both > 0) {
            throw new RuntimeException("{$both} account(s) hold both SUPER_ADMIN and FINANCE_OFFICER. Remove one role from each before migrating.");
        }

        $this->replace(<<<'SQL'
                        (new_role = 'ADMIN' AND r.name IN ('SUPER_ADMIN', 'MEDICAL_ADMIN'))
                     OR (new_role IN ('SUPER_ADMIN', 'MEDICAL_ADMIN') AND r.name = 'ADMIN')
                     OR (new_role = 'SUPER_ADMIN' AND r.name = 'FINANCE_OFFICER')
                     OR (new_role = 'FINANCE_OFFICER' AND r.name = 'SUPER_ADMIN')
        SQL, "'ADMIN', 'SUPER_ADMIN', 'MEDICAL_ADMIN', 'FINANCE_OFFICER'");
    }

    public function down(): void
    {
        $this->replace(<<<'SQL'
                        (new_role = 'ADMIN' AND r.name IN ('SUPER_ADMIN', 'MEDICAL_ADMIN'))
                     OR (new_role IN ('SUPER_ADMIN', 'MEDICAL_ADMIN') AND r.name = 'ADMIN')
        SQL, "'ADMIN', 'SUPER_ADMIN', 'MEDICAL_ADMIN'");
    }

    private function replace(string $rules, string $guarded): void
    {
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION enforce_role_combination() RETURNS trigger
            LANGUAGE plpgsql
            AS \$\$
            DECLARE
                new_role text;
                conflicting text;
            BEGIN
                SELECT name INTO new_role FROM roles WHERE id = NEW.role_id;

                IF new_role NOT IN ({$guarded}) THEN
                    RETURN NEW;
                END IF;

                PERFORM pg_advisory_xact_lock(hashtextextended(NEW.model_type || ':' || NEW.model_id::text, 0));

                SELECT r.name INTO conflicting
                FROM model_has_roles mhr
                JOIN roles r ON r.id = mhr.role_id
                WHERE mhr.model_type = NEW.model_type
                  AND mhr.model_id = NEW.model_id
                  AND (
            {$rules}
                  )
                LIMIT 1;

                IF conflicting IS NOT NULL THEN
                    RAISE EXCEPTION 'role_combination_not_allowed: % cannot be combined with %', new_role, conflicting
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END
            \$\$
        SQL);
    }
};
