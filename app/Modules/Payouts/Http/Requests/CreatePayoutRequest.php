<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreatePayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process`, step-up and Idempotency-Key on the route; the amount is checked against the ledger under lock
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'doctor_profile_id' => ['required', 'uuid'],
            /** Minor units (centavos). The server checks it against the withdrawable balance; it is never trusted. */
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ];
    }
}
