<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A doctor HMO acceptance to be verified. */
final class StoreAcceptanceRequest extends FormRequest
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
            /** Null or absent means every plan. */
            'hmo_plan_id' => ['sometimes', 'nullable', 'uuid'],
            'consultation_type' => ['required', 'string', Rule::in(['ONLINE', 'IN_PERSON'])],
            /** Required for IN_PERSON, forbidden for ONLINE. */
            'clinic_location_id' => ['required_if:consultation_type,IN_PERSON', 'prohibited_if:consultation_type,ONLINE', 'nullable', 'uuid'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'effective_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31', 'after_or_equal:effective_from'],
            'loa_required' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
