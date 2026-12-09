<?php

namespace App\Modules\Payouts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve or cancel: sensitive, so a reason is required (rbac-permissions.md §7). */
final class DecidePayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payouts.process` and step-up on the route; maker-checker under lock in PayoutOperations
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }
}
