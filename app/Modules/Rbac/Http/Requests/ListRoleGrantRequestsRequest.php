<?php

namespace App\Modules\Rbac\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /admin/role-grant-requests. */
final class ListRoleGrantRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's gate
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            /** A pending request whose 72 hours are up counts as EXPIRED. */
            'status' => ['sometimes', Rule::in(['PENDING', 'APPROVED', 'REJECTED', 'CANCELLED', 'EXPIRED'])],
        ];
    }
}
