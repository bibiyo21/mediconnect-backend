<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListMembershipsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.submit` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'patient_profile_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
