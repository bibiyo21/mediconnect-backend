<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approve what was submitted. */
final class VerifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission, then the service's ownership and clinic checks
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
