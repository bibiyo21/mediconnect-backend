<?php

namespace App\Modules\Authentication\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Two-step sign-in changes ask for the current password again. */
final class CurrentPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the signed-in account's own factor
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['current_password' => ['required', 'string', 'max:200']];
    }
}
