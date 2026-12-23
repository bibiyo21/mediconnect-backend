<?php

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListRefundsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:refunds.approve` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** `1`: only refunds a person must look at, of any status (or of `status` when given), longest waiting first. */
            'needs_review' => ['sometimes', 'boolean'],
            /** `1`: only refunds that explain a difference to the provider's statement (returned twice, handled outside, or an amount that cannot be booked). */
            'outside_books' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'string', 'in:REQUESTED,APPROVED,PROCESSING,SUCCEEDED,FAILED,REJECTED,CLOSED'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
