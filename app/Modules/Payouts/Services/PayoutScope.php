<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Users\Models\User;

/**
 * Which payouts a user may see with a permission (rbac-permissions.md §5): all of them (G) or, as a doctor, their own (SD). The AC scope of
 * a clinic manager has nothing to show yet: payouts go to doctors only, and clinic shares are not built.
 */
final class PayoutScope
{
    public function isGlobal(User $user, string $permission): bool
    {
        if (! $user->can($permission)) {
            return false;
        }

        return $user->getRoleNames()->contains(fn (string $role) => $role === 'SUPER_ADMIN' || $this->grant($role, $permission) === 'G');
    }

    public function doctorId(User $user, string $permission): ?string
    {
        if (! $user->can($permission) || ! $user->hasRole('DOCTOR') || $this->grant('DOCTOR', $permission) !== 'SD') {
            return null;
        }
        $id = DoctorProfile::query()->where('user_id', $user->id)->value('id');

        return is_string($id) ? $id : null;
    }

    /** The matrix's scope code. Permission names contain dots, so config() dot notation cannot reach them. */
    private function grant(string $role, string $permission): ?string
    {
        return ((array) config("rbac.grants.{$role}", []))[$permission] ?? null;
    }
}
