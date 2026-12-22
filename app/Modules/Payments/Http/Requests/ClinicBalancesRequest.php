<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ClinicBalancesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payments.view` on the route; ClinicPaymentLists narrows to global or the caller's own locations
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'clinic_id' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
