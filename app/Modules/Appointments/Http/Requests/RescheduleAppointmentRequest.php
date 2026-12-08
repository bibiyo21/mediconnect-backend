<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RescheduleAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.reschedule') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Your own ACTIVE hold on the new time, from POST /availability/holds, for the same patient. */
            'reservation_id' => ['required', 'uuid'],
        ];
    }
}
