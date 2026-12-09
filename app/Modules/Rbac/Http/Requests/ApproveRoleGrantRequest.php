<?php

namespace App\Modules\Rbac\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/role-grant-requests/{id}/approve: an optional note for the audit log. */
final class ApproveRoleGrantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's gate, step-up and key; who may approve this request is checked under lock in RoleGrantRequests
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Why you approve. Optional; kept in the audit log. */
            'reason' => ['nullable', 'string', 'min:5', 'max:1000'],
        ];
    }
}
