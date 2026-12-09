<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The doctor's payout destination. Digits only after spaces and dashes are dropped; the number is never echoed back. */
final class SetPayoutAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process` and step-up on the route
    }

    protected function prepareForValidation(): void
    {
        $number = $this->input('account_number');
        if (is_string($number)) {
            $this->merge(['account_number' => preg_replace('/[\s-]+/', '', $number)]);
        }
        $bank = $this->input('bank_code');
        if (is_string($bank)) {
            $this->merge(['bank_code' => strtoupper(trim($bank))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', 'in:BANK,EWALLET'],
            'bank_code' => ['required', 'string', 'regex:/^[A-Z0-9_]{2,20}$/'],
            'account_name' => ['required', 'string', 'min:2', 'max:120'],
            'account_number' => ['required', 'string', 'regex:/^[0-9]{8,20}$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
