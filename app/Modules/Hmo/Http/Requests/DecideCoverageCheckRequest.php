<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DecideCoverageCheckRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('hmos.verify_coverage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** UNAVAILABLE: the HMO could not be reached; it can still be answered later. */
            'status' => ['required', 'string', Rule::in(['VERIFIED', 'REJECTED', 'UNAVAILABLE'])],
            /** Required for an appointment check: `appointment.starts_at` as listed, so an answer for a visit that moved is refused. */
            'expected_starts_at' => ['sometimes', 'nullable', 'date'],
            /** The HMO's approval (LOA) reference. Stored encrypted, never returned. */
            'loa_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** Administrative note, no health information. Stored encrypted, never returned. */
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
