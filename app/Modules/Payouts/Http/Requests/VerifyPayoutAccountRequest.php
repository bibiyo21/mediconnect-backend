<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Verifying the account the person has just read: its id (so a later change is never verified by mistake) and a reason. */
final class VerifyPayoutAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process` and step-up on the route; the two-person rule is enforced under lock in PayoutAccounts::verify
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
