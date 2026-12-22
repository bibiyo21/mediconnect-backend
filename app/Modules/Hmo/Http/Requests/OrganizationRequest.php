<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create an organization, or approve a submission into one (a subclass of both shapes). */
class OrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.verify` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Brand or common name. */
            'canonical_name' => ['required', 'string', 'min:2', 'max:200'],
            /** Registered name with its legal suffixes. Defaults to the canonical name. */
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'organization_type' => ['sometimes', 'string', Rule::in(['HMO', 'INSURER', 'TPA', 'OTHER'])],
            'regulatory_status' => ['sometimes', 'string', Rule::in(['WITH_CERTIFICATE_OF_AUTHORITY', 'NOT_LISTED', 'UNKNOWN'])],
            /** Only ever copied from a source document; never invented. */
            'ic_license_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            /** Where the information comes from. Required to verify. */
            'source_reference' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'source_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
        ];
    }

    /** @return array{canonical_name: string, legal_name?: string|null, organization_type: string, regulatory_status: string, ic_license_number?: string|null, source_reference?: string|null, source_date?: string|null} */
    public function organization(): array
    {
        /** @var array{canonical_name: string, legal_name?: string|null, organization_type?: string, regulatory_status?: string, ic_license_number?: string|null, source_reference?: string|null, source_date?: string|null} $v */
        $v = $this->validated();

        return [...$v, 'organization_type' => $v['organization_type'] ?? 'HMO', 'regulatory_status' => $v['regulatory_status'] ?? 'UNKNOWN'];
    }
}
