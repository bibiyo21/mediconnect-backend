<?php

namespace App\Modules\Rbac\Http\Requests;

use App\Modules\Rbac\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/role-grant-requests: who should get which role, and why. */
final class CreateRoleGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:manage-role-grants` (an active SUPER_ADMIN holding roles.manage), step-up and Idempotency-Key on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The account that should receive the role. Not your own. */
            'user_id' => ['required', 'uuid'],
            /** Only roles that need a second SUPER_ADMIN's approval: FINANCE_OFFICER. */
            'role' => ['required', 'string', Rule::in(self::roles())],
            /** Why this person needs the role. Shown to the approver and kept in the audit log. */
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /** @return list<string> */
    public static function roles(): array
    {
        return array_values(array_map(fn (Role $r) => $r->value, array_filter(Role::cases(), fn (Role $r) => $r->needsSecondApproval())));
    }
}
