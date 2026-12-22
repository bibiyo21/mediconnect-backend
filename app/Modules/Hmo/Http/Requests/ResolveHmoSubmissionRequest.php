<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ResolveHmoSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.verify` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The existing, verified organization the patient meant. An id that was merged away resolves to where it went. */
            'hmo_id' => ['required', 'uuid'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
