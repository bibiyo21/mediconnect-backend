<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A clinic or doctor proposes a new time. Who the caller is to this appointment is judged on the locked row. */
final class ProposeRescheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.reschedule') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** A time of the same doctor and service, from GET /doctors/{id}/availability. */
            'slot_id' => ['required', 'uuid'],
        ];
    }
}
