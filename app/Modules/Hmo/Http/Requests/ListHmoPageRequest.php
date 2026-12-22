<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Paging for the HMO lists; `status` and `q` apply only where the route's reader uses them. */
final class ListHmoPageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission decides
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            /** Submissions: PENDING_REVIEW, NEEDS_INFO (default: both open states), APPROVED_NEW, RESOLVED_TO_EXISTING or REJECTED. Directory: ACTIVE, INACTIVE or MERGED. Duplicates: OPEN (default), RESOLVED or DISMISSED. */
            'status' => ['sometimes', 'string', Rule::in(['PENDING_REVIEW', 'NEEDS_INFO', 'APPROVED_NEW', 'RESOLVED_TO_EXISTING', 'REJECTED', 'ACTIVE', 'INACTIVE', 'MERGED', 'OPEN', 'RESOLVED', 'DISMISSED'])],
            'verification_status' => ['sometimes', 'string', Rule::in(['UNVERIFIED', 'PENDING', 'VERIFIED', 'REJECTED'])],
            /** Part of a canonical or legal name. */
            'q' => ['sometimes', 'string', 'min:1', 'max:100'],
        ];
    }
}
