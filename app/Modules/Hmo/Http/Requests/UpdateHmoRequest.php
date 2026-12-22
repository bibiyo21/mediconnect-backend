<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateHmoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.verify` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'canonical_name' => ['sometimes', 'string', 'min:2', 'max:200'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'organization_type' => ['sometimes', 'string', Rule::in(['HMO', 'INSURER', 'TPA', 'OTHER'])],
            'regulatory_status' => ['sometimes', 'string', Rule::in(['WITH_CERTIFICATE_OF_AUTHORITY', 'NOT_LISTED', 'UNKNOWN'])],
            'ic_license_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'source_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            /** VERIFIED needs a source reference. A merged organization cannot be changed (merge is its own action). */
            'verification_status' => ['sometimes', 'string', Rule::in(['UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED'])],
            'status' => ['sometimes', 'string', Rule::in(['ACTIVE', 'INACTIVE'])],
        ];
    }
}
