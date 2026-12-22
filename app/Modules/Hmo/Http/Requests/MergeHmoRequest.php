<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MergeHmoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.merge`, step-up and Idempotency-Key on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The organization that stays. Must be ACTIVE and not merged. */
            'destination_hmo_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
