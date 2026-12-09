<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListCommissionRulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payments.commission.manage` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            /** Rules per page (default 25, at most 100). */
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
