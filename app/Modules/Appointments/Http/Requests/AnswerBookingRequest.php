<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve and decline: no body. Whether the caller is this appointment's clinic or doctor is judged on the locked row. */
final class AnswerBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.approve') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
