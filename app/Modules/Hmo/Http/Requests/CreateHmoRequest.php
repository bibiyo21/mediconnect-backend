<?php

namespace App\Modules\Hmo\Http\Requests;

final class CreateHmoRequest extends OrganizationRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Verify the organization now. Needs `source_reference`. Default false: it is created UNVERIFIED and never shown to patients. */
            'verify' => ['sometimes', 'boolean'],
        ];
    }
}
