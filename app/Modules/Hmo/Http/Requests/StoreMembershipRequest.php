<?php

namespace App\Modules\Hmo\Http\Requests;

use App\Modules\Hmo\Rules\MembershipNumberFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.submit` on the route; ownership in the service
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Your own patient profile or an authorized dependent's. */
            'patient_profile_id' => ['required', 'uuid'],
            /** A verified organization. Give this or `hmo_submission_id`, not both. */
            'hmo_id' => ['required_without:hmo_submission_id', 'prohibits:hmo_submission_id', 'nullable', 'uuid'],
            /** Your own open submission, while the organization is under review. */
            'hmo_submission_id' => ['required_without:hmo_id', 'nullable', 'uuid'],
            'hmo_plan_id' => ['sometimes', 'nullable', 'uuid'],
            /** 4 to 40 letters or digits; spaces and hyphens are ignored. Never returned in full. */
            'membership_number' => ['required', 'string', 'max:80', new MembershipNumberFormat],
            'member_name' => ['required', 'string', 'min:2', 'max:200'],
            'principal_member_id' => ['sometimes', 'nullable', 'uuid'],
            'relationship_to_principal' => ['sometimes', 'nullable', 'string', Rule::in(['SELF', 'SPOUSE', 'CHILD', 'PARENT', 'OTHER'])],
            'valid_from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
        ];
    }
}
