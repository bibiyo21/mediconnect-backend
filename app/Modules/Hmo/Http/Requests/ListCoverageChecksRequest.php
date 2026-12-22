<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListCoverageChecksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('hmos.verify_coverage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'clinic_location_id' => ['required', 'uuid'],
            /** PENDING when left out. */
            'status' => ['sometimes', 'string', Rule::in(['PENDING', 'VERIFIED', 'REJECTED', 'UNAVAILABLE'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
