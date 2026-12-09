<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Cancel releases the reserved money, so it must say which status the operator saw: a stale page cannot cancel a payout that has moved on. */
final class CancelPayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process` and step-up on the route; maker-checker under lock in PayoutOperations
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            /** The payout status the caller last saw. Required. A different current status is refused with 409 `payout_status_changed` and nothing changes. */
            'expected_status' => ['required', 'string', 'in:DRAFT,APPROVED,PAID,CANCELLED'],
        ];
    }
}
