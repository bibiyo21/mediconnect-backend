<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Owner decision 2026-12-09: SUPER_ADMIN may not hold payouts.process (config/rbac.php super_admin_excluded).
 * RbacSeeder enforces that when it runs, but a database migrated earlier keeps the old grant until someone re-seeds,
 * so the exclusion would fail open. This removes the grant in place. Nothing else is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("DELETE FROM role_has_permissions
            WHERE role_id IN (SELECT id FROM roles WHERE name = 'SUPER_ADMIN')
              AND permission_id IN (SELECT id FROM permissions WHERE name = 'payouts.process')");
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::statement("INSERT INTO role_has_permissions (permission_id, role_id)
            SELECT p.id, r.id FROM permissions p JOIN roles r ON r.name = 'SUPER_ADMIN' AND r.guard_name = p.guard_name
            WHERE p.name = 'payouts.process'
            ON CONFLICT DO NOTHING");
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
