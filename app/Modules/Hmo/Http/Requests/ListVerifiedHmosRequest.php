<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListVerifiedHmosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.view` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Part of a name. */
            'q' => ['sometimes', 'string', 'min:1', 'max:100'],
            /** `plans` adds each organization's verified plans. */
            'include' => ['sometimes', 'string', Rule::in(['plans'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
