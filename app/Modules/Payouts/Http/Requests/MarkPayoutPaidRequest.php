<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MarkPayoutPaidRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process` and step-up on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The bank's reference of the transfer made by hand. Letters, digits and . _ / -; kept in upper case; one reference per payout. */
            'bank_reference' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9._\/-]+$/'],
            /** The payout status the caller last saw. A different current status is refused with 409 `payout_status_changed` and nothing changes. */
            'expected_status' => ['nullable', 'string', 'in:DRAFT,APPROVED,PAID,CANCELLED'],
        ];
    }
}
