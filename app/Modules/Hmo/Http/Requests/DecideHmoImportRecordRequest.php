<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DecideHmoImportRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.import` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in(['APPROVE', 'REJECT', 'DEFER'])],
            /** `current.version` of the row as reviewed. Required to APPROVE a row whose `current` is not null. */
            'organization_version' => ['nullable', 'string', 'size:64'],
        ];
    }
}
