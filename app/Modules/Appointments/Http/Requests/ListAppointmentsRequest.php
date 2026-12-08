<?php

namespace App\Modules\Appointments\Http\Requests;

use App\Modules\Appointments\Enums\AppointmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAppointmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.view') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** patient (default: yours and your dependants'), doctor (your own as a doctor) or clinic (needs clinic_id). */
            'as' => ['sometimes', 'string', 'in:patient,doctor,clinic'],
            'clinic_id' => ['required_if:as,clinic', 'uuid'],
            'clinic_location_id' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::enum(AppointmentStatus::class)],
            /** Start time range (ISO 8601). */
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
            /** asc (default: soonest first) or desc. */
            'order' => ['sometimes', 'string', 'in:asc,desc'],
            'cursor' => ['sometimes', 'string', 'max:500'],
        ];
    }
}
