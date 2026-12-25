<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class HoldTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.create') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** How the visit will be booked; SELF_PAY when left out. */
            'payer_type' => ['sometimes', 'string', 'in:SELF_PAY,HMO'],
        ];
    }
}
