<?php

namespace App\Modules\Appointments\Http\Requests;

use App\Modules\Appointments\Enums\AppointmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Complete: an optional stale-screen guard. Whether the caller is this appointment's doctor or clinic is judged on the locked row. */
final class CompleteAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.complete') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Optional guard: the status the caller last saw. When sent and the appointment now has another one, nothing changes (409 `appointment_status_changed`, `errors.current_status`). */
            'expected_status' => ['sometimes', 'nullable', Rule::enum(AppointmentStatus::class)],
        ];
    }
}
