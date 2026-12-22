<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AddHmoAliasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.manage_aliases` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'alias_name' => ['required', 'string', 'min:2', 'max:200'],
            'alias_type' => ['required', 'string', Rule::in(['BRAND', 'ABBREVIATION', 'LEGAL_VARIANT', 'COMMON_MISSPELLING'])],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
