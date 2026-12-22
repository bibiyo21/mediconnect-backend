<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** What the clinic collected, in minor units. The amount due is the fee fixed at booking, read on the server. */
final class RecordClinicPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // membership and permission at the visit's location, in ClinicPaymentRecords
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount_collected' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            // Required when less than the fee was collected; NOT_COLLECTED for zero. LEGAL_DISCOUNT never says which discount.
            'shortfall_reason' => ['nullable', 'string', 'in:LEGAL_DISCOUNT,CLINIC_DISCOUNT,PARTIAL_PAYMENT,NOT_COLLECTED'],
        ];
    }
}
