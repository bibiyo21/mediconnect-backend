<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST, `plan_name` required) or change (PATCH) a plan. Only what a source states. */
final class SavePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.verify` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_name' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'min:1', 'max:200'],
            'plan_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'plan_category' => ['sometimes', 'nullable', 'string', Rule::in(['CORPORATE', 'INDIVIDUAL'])],
            'coverage_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'effective_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'effective_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', ...($this->filled('effective_from') ? ['after_or_equal:effective_from'] : [])],
            'consultation_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'copay_rule' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'loa_required' => ['sometimes', 'nullable', 'boolean'],
            'eligibility_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            /** VERIFIED (needs `source_reference`) is the only status patients see. */
            'verification_status' => ['sometimes', 'string', Rule::in(['UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED'])],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
