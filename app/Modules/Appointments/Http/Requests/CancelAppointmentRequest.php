<?php

namespace App\Modules\Appointments\Http\Requests;

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\RefundEligibility;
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
            'reason' => ['required', Rule::enum(CancellationReason::class)->except([CancellationReason::BookingDeclined])],
            /** Optional guard: the `refund_eligibility` the caller was shown (from `cancellation_preview`; null = nothing to refund). When sent and the outcome now differs, nothing is cancelled (409 `refund_changed`). Omit to cancel whatever the outcome. */
            'expected_refund_eligibility' => ['sometimes', 'nullable', Rule::enum(RefundEligibility::class)],
            /** Optional guard: true when `cancellation_preview.refund_by_itself` was shown, false when it was not. When sent and it now differs (the clinic approved meanwhile), nothing is cancelled (409 `refund_changed`). Omit to cancel whatever the outcome. */
            'expected_refund_by_itself' => ['sometimes', 'boolean'],
        ];
    }
}
