<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SelfPayConsentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.create') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** True: you agree to pay this visit yourself. */
            'consent' => ['required', 'accepted'],
            /** The fee you were shown (the appointment's `fee.amount`, minor units). It never sets the price. */
            'accepted_fee_amount' => ['required', 'integer', 'min:0'],
        ];
    }
}
