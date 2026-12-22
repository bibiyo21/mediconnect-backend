<?php

namespace App\Modules\Hmo\Http\Requests;

use App\Modules\Hmo\Rules\MembershipNumberFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Only the keys sent change. The patient and the organization cannot: remove the card and add another. */
final class UpdateMembershipRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.submit` on the route; ownership in the service
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'patient_profile_id' => ['prohibited'],
            'hmo_id' => ['prohibited'],
            'hmo_submission_id' => ['prohibited'],
            'hmo_plan_id' => ['sometimes', 'nullable', 'uuid'],
            'membership_number' => ['sometimes', 'required', 'string', 'max:80', new MembershipNumberFormat],
            'member_name' => ['sometimes', 'required', 'string', 'min:2', 'max:200'],
            'principal_member_id' => ['sometimes', 'nullable', 'uuid'],
            'relationship_to_principal' => ['sometimes', 'nullable', 'string', Rule::in(['SELF', 'SPOUSE', 'CHILD', 'PARENT', 'OTHER'])],
            'valid_from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
        ];
    }
}
