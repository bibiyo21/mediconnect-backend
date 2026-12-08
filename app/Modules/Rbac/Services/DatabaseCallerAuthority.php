<?php

namespace App\Modules\Rbac\Services;

use App\Shared\Contracts\CallerAuthority;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Account status, roles, direct permissions, clinic memberships, doctor status and assignments, and guardian links. Any gain or loss
 * changes the stamp. A new source of standing must be added here.
 */
final class DatabaseCallerAuthority implements CallerAuthority
{
    public function stamp(string $userId): string
    {
        $rows = DB::select(<<<'SQL'
            SELECT 'user:' || status AS g FROM users WHERE id = :u1
            UNION ALL SELECT 'role:' || role_id FROM model_has_roles WHERE model_id = :u2
            UNION ALL SELECT 'perm:' || permission_id FROM model_has_permissions WHERE model_id = :u3
            UNION ALL SELECT 'member:' || id || ':' || member_role FROM clinic_members WHERE user_id = :u4 AND status = 'ACTIVE'
            UNION ALL SELECT 'doctor:' || id || ':' || onboarding_status FROM doctor_profiles WHERE user_id = :u5
            UNION ALL SELECT 'assignment:' || a.id FROM doctor_clinic_assignments a JOIN doctor_profiles d ON d.id = a.doctor_profile_id
                WHERE d.user_id = :u6 AND a.status = 'ACTIVE'
            UNION ALL SELECT 'ward:' || w.id FROM dependents w JOIN patient_profiles p ON p.id = w.guardian_patient_profile_id
                WHERE p.user_id = :u7 AND w.authorization_status = 'AUTHORIZED'
            ORDER BY g
            SQL, array_fill_keys(['u1', 'u2', 'u3', 'u4', 'u5', 'u6', 'u7'], $userId));

        return hash('sha256', implode('|', array_map(fn (stdClass $row) => (string) $row->g, $rows)));
    }
}
