<?php

namespace App\Modules\Hmo\Http\Requests;

final class ApproveHmoSubmissionRequest extends OrganizationRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // An approved organization is verified at once, so its source is required.
            'source_reference' => ['required', 'string', 'min:3', 'max:2000'],
            /** Internal note kept with the decision. */
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array{canonical_name: string, legal_name?: string|null, organization_type: string, regulatory_status: string, ic_license_number?: string|null, source_reference: string, source_date?: string|null} */
    public function verifiedOrganization(): array
    {
        return [...$this->organization(), 'source_reference' => (string) $this->validated('source_reference')];
    }
}
