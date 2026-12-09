<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Users\Models\User;
use Illuminate\Database\Query\Builder;

/**
 * Which appointments a user may count with a permission (rbac-permissions.md §5): everything (G), their own as a doctor (SD) and those at
 * clinic locations where their membership role holds it (AC). The O scope (payments.view of a patient) never counts here.
 */
final class ReportScope
{
    public function __construct(private readonly ClinicAccess $clinics) {}

    public function isGlobal(User $user, string $permission): bool
    {
        if (! $user->can($permission)) {
            return false;
        }

        // SUPER_ADMIN holds every permission this report asks about (config rbac.super_admin_excluded is clinical only).
        return $user->getRoleNames()->contains(fn (string $role) => $role === 'SUPER_ADMIN' || $this->grant($role, $permission) === 'G');
    }

    public function doctorId(User $user, string $permission): ?string
    {
        if (! $user->hasRole('DOCTOR') || $this->grant('DOCTOR', $permission) !== 'SD') {
            return null;
        }
        $id = DoctorProfile::query()->where('user_id', $user->id)->value('id');

        return is_string($id) ? $id : null;
    }

    /** @return list<string> */
    public function locationIds(User $user, string $permission): array
    {
        $ids = [];
        foreach ($this->clinics->memberClinicIds($user) as $clinicId) {
            foreach ($this->clinics->allowedLocationIds($user, $permission, $clinicId) as $locationId) {
                // allowedLocationIds includes global grants; only memberships count towards a scoped report.
                if ($this->clinics->memberAllowsAtLocation($user, $permission, $locationId)) {
                    $ids[] = $locationId;
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /** The matrix's scope code. Permission names contain dots, so config() dot notation cannot reach them. */
    private function grant(string $role, string $permission): ?string
    {
        return ((array) config("rbac.grants.{$role}", []))[$permission] ?? null;
    }

    /**
     * Narrows a query on `appointments` to one doctor's own plus the given locations. Nothing given means nothing matches.
     *
     * @param  list<string>  $locationIds
     */
    public static function restrict(Builder $query, ?string $doctorId, array $locationIds): void
    {
        $query->where(function (Builder $q) use ($doctorId, $locationIds): void {
            $q->whereIn('appointments.clinic_location_id', $locationIds);
            if ($doctorId !== null) {
                $q->orWhere('appointments.doctor_profile_id', $doctorId);
            }
        });
    }
}
