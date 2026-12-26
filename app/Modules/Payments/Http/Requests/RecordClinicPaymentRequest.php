<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Services\ClinicPaymentRecords;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What the clinic collected, in minor units. The amount due is read on the server: the fee fixed at booking for an HMO visit, the desk
 * part of the accepted terms for a self-pay one.
 */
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
            // The rest the form showed (`due_at_clinic` of the visit), for a self-pay visit: with another rest by now nothing is written.
            'expected_balance' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            // Required for a self-pay visit.
            'method' => ['nullable', 'string', 'in:'.implode(',', ClinicPaymentRecords::METHODS)],
            // The clinic's own slip or transaction number, with a digit and no two words side by side. No names or health details.
            'reference' => ['nullable', 'string', 'max:64', 'regex:/^(?=.*[0-9])(?!.*[A-Za-z]\.? +[A-Za-z])[A-Za-z0-9 ._\/#-]+$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['reference.regex' => 'Write only the slip or transaction number, such as "SLIP-12" or "BPI 991", without names or notes.'];
    }
}
