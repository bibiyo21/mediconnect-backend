<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Refuse or withdraw, with the reason. */
final class RejectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission, then the service's ownership and clinic checks
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
