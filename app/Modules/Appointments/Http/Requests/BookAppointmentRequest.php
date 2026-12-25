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
            /** SELF_PAY, or HMO with `hmo_membership_id`. */
            'payer_type' => ['required', 'string', 'in:SELF_PAY,HMO'],
            /** The patient's saved HMO card. Required for HMO, refused for SELF_PAY. */
            'hmo_membership_id' => ['required_if:payer_type,HMO', 'prohibited_unless:payer_type,HMO', 'uuid'],
            /** `terms_hash` from GET /availability/holds/{id}/terms: book only if the terms are still those. */
            'accepted_terms' => ['sometimes', 'string', 'size:64'],
        ];
    }
}
