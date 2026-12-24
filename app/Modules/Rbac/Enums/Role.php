<?php

namespace App\Modules\Rbac\Enums;

/**
 * Platform roles (CLAUDE.md §20.1). Roles are global labels; which clinics a
 * clinic role applies to is held in clinic_members (D-17), not in Spatie teams.
 */
enum Role: string
{
    case SuperAdmin = 'SUPER_ADMIN';
    case Admin = 'ADMIN';
    case MedicalAdmin = 'MEDICAL_ADMIN';
    case Doctor = 'DOCTOR';
    case Patient = 'PATIENT';
    case ClinicManager = 'CLINIC_MANAGER';
    case ClinicStaff = 'CLINIC_STAFF';
    case FinanceOfficer = 'FINANCE_OFFICER';
    case SupportAgent = 'SUPPORT_AGENT';
    case Moderator = 'MODERATOR';

    /**
     * Whether the matrix (config/rbac.php) gives any of these roles the permission platform-wide (G). Only the scope is read: check `can()`
     * too (permissions held directly or not yet seeded). SUPER_ADMIN counts only for what it holds (`rbac.super_admin_excluded`), so another
     * role's `can()` cannot make it a platform-wide reader of clinical content. A missing or unknown scope or role is refused.
     *
     * @param  array<array-key, string>  $roleNames
     */
    public static function anyHoldsGlobally(array $roleNames, string $permission): bool
    {
        // Permission names contain dots, so config() dot notation cannot reach them.
        $superAdminHolds = ! in_array($permission, (array) config('rbac.super_admin_excluded'), true);

        return array_any($roleNames, fn (string $role) => $role === self::SuperAdmin->value
            ? $superAdminHolds
            : (((array) config("rbac.grants.{$role}", []))[$permission] ?? null) === 'G');
    }

    /** Roles that must use MFA (rbac-permissions.md §2). */
    public function requiresMfa(): bool
    {
        return in_array($this, [
            self::SuperAdmin, self::Admin, self::MedicalAdmin, self::ClinicManager,
            self::FinanceOfficer, self::SupportAgent, self::Moderator,
        ], true);
    }

    /**
     * Roles that one SUPER_ADMIN cannot grant alone: a second SUPER_ADMIN must approve (HAG-87, sec-p6 M-1). SUPER_ADMIN is gated too, or one
     * SUPER_ADMIN could mint a second account to approve its own requests (sec-financegrant H-1); the first two are bootstrapped from the shell
     * (`rbac:bootstrap-super-admin`). Keep this in step with the CHECK of role_grant_requests.
     */
    public function needsSecondApproval(): bool
    {
        return $this === self::FinanceOfficer || $this === self::SuperAdmin;
    }

    /**
     * Roles that one SUPER_ADMIN cannot remove alone (sec-financegrant H-1: removing the honest SUPER_ADMINs would silence the approval
     * notices). Revoking FINANCE_OFFICER stays one step: taking money access away is always safe.
     */
    public function needsSecondApprovalToRevoke(): bool
    {
        return $this === self::SuperAdmin;
    }

    /**
     * Roles that may not be held together with this one (D-32: the grant
     * reviewer cannot also be a grant requester; sec-financegrant M-2: a
     * SUPER_ADMIN does not move payout money, so it never holds FINANCE_OFFICER).
     * Keep in step with the model_has_roles_combination_guard trigger.
     *
     * @return list<self>
     */
    public function incompatibleWith(): array
    {
        return match ($this) {
            self::Admin => [self::SuperAdmin, self::MedicalAdmin],
            self::SuperAdmin => [self::Admin, self::FinanceOfficer],
            self::MedicalAdmin => [self::Admin],
            self::FinanceOfficer => [self::SuperAdmin],
            default => [],
        };
    }
}
