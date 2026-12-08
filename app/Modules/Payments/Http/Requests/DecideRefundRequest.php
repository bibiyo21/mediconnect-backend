<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve or reject: sensitive, so a reason is required (rbac-permissions.md §7). The patient never sees it. */
final class DecideRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:refunds.approve` and step-up on the route; maker-checker under lock in RefundDecisions
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:500']];
    }
}
