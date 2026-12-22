<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AddBenefitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.verify` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'benefit_type' => ['required', 'string', 'max:64'],
            'description' => ['required', 'string', 'max:2000'],
            /** Centavos, with `currency`. */
            'limit_amount' => ['sometimes', 'nullable', 'required_with:currency', 'integer', 'min:0', 'max:100000000000'],
            'currency' => ['sometimes', 'nullable', 'required_with:limit_amount', 'string', 'regex:/^[A-Z]{3}$/'],
            'limit_count' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'source_reference' => ['required', 'string', 'max:2000'],
        ];
    }
}
