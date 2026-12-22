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
        return ['decision' => ['required', 'string', Rule::in(['APPROVE', 'REJECT', 'DEFER'])]];
    }
}
