<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Who may ask: a role that can answer a booking. Which bookings is decided by their memberships, in the service. */
final class AwaitingAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.approve') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** 0 to send the numbers only: no booking row, and so no patient name, is then read. */
            'rows' => ['sometimes', 'boolean'],
        ];
    }
}
