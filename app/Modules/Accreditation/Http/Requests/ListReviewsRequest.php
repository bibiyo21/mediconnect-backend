<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The reviewers queue. */
final class ListReviewsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission, then the service's ownership and clinic checks
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(['SELF_REPORTED', 'PENDING', 'VERIFIED', 'REJECTED', 'EXPIRED'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
