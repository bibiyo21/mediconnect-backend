<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SubmitHmoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.submit` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The HMO name as the person typed it. */
            'input' => ['required', 'string', 'min:2', 'max:200'],
        ];
    }
}
