<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListMyPayoutsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.view` on the route; the controller reads the caller's own doctor profile only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:DRAFT,APPROVED,PROCESSING,PAID,FAILED,CANCELLED'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
