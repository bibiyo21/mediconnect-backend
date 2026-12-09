<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListPayoutsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.view` on the route; PayoutReader narrows the rows to the caller's scope
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'string', 'in:DRAFT,APPROVED,PROCESSING,PAID,FAILED,CANCELLED'],
            'doctor_profile_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
