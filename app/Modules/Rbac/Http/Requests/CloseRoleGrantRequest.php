<?php

namespace App\Modules\Rbac\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/role-grant-requests/{id}/reject and /cancel: the reason is required. */
final class CloseRoleGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's gate, step-up and key; who may reject or cancel is checked under lock in RoleGrantRequests
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Why the request is rejected or withdrawn. Kept in the audit log. */
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
