<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Validation\Rule;

/** The staged rows of one import, filtered. */
final class ListHmoImportRecordsRequest extends ListHmoImportRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'diff_type' => ['sometimes', 'string', Rule::in(['NEW', 'CHANGED', 'UNCHANGED', 'REMOVED'])],
            'review_decision' => ['sometimes', 'string', Rule::in(['PENDING', 'APPROVE', 'REJECT', 'DEFER'])],
        ];
    }
}
