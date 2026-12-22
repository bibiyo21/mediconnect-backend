<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A clinic location accreditation to be verified. */
final class StoreAccreditationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission, then the service's ownership and clinic checks
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'hmo_id' => ['required', 'uuid'],
            'accreditation_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'effective_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31', 'after_or_equal:effective_from'],
        ];
    }
}
