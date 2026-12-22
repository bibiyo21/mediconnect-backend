<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Paging for imports and their rows. */
class ListHmoImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.import` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
