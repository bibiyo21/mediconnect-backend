<?php

namespace App\Modules\Hmo\Http\Requests;

use App\Modules\Hmo\Services\HmoDuplicates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ClassifyHmoDuplicateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.review_duplicates` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** NOT_DUPLICATE dismisses the pair; any other answer resolves it. Classifying never merges: use the merge action for that. */
            'relationship_type' => ['required', 'string', Rule::in(HmoDuplicates::RELATIONSHIPS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
