<?php

namespace App\Modules\Rbac\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/users/{userId}/mfa-reset: why. */
final class ResetStaffMfaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:reset-staff-mfa`, step-up and Idempotency-Key on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:1000']];
    }
}
