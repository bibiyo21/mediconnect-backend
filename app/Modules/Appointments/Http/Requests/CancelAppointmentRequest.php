<?php

namespace App\Modules\Appointments\Http\Requests;

use App\Modules\Appointments\Enums\CancellationReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CancelAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.cancel') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** Patients: SCHEDULE_CONFLICT, NO_LONGER_NEEDED, BOOKED_BY_MISTAKE, OTHER. Doctors: DOCTOR_UNAVAILABLE, CLINIC_CLOSED, OTHER. Clinic staff: the same and PATIENT_REQUEST. */
            'reason' => ['required', Rule::enum(CancellationReason::class)],
        ];
    }
}
