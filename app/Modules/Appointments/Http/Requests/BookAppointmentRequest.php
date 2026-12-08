<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class BookAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.create') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Your own ACTIVE hold from POST /availability/holds. The patient, doctor, time and fee all come from it. */
            'reservation_id' => ['required', 'uuid'],
            /** Only self-pay can be booked for now. */
            'payer_type' => ['required', 'string', 'in:SELF_PAY'],
        ];
    }
}
