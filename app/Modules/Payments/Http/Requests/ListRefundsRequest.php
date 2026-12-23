<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListRefundsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:refunds.approve` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:REQUESTED,APPROVED,PROCESSING,SUCCEEDED,FAILED,REJECTED,CLOSED'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
