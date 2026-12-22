<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A reason code only: no free text reaches the record. */
final class VoidClinicPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payments.reconcile` and step-up on the route; conflicts of interest under lock in ClinicPaymentRecords
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'in:WRONG_AMOUNT,WRONG_VISIT,CLINIC_REFUNDED,OTHER']];
    }
}
