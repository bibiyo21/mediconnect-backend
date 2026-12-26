<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Which lawful discount and how much, in minor units. Nothing that identifies the ID or says anything about the patient's health. */
final class RecordLawfulDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // membership and permission at the visit's location, in ClinicPaymentRecords
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', 'in:SENIOR_CITIZEN,PWD'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            // Staff confirm that they saw the ID.
            'id_checked' => ['required', 'boolean', 'accepted'],
        ];
    }
}
