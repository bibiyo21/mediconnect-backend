<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve: sensitive, so a reason is required (rbac-permissions.md §7). `expected_status` is optional here; cancel requires it (CancelPayoutRequest). */
final class DecidePayoutRequest extends FormRequest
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
            /** The payout status the caller last saw. A different current status is refused with 409 `payout_status_changed` and nothing changes. */
            'expected_status' => ['nullable', 'string', 'in:DRAFT,APPROVED,PAID,CANCELLED'],
        ];
    }
}
