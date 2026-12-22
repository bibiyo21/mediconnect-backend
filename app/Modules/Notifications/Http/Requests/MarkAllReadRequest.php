<?php

namespace App\Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MarkAllReadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // only the signed-in user's own rows are touched
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The newest notification the person has seen (the first one in their list). It and every older one are marked read. */
            'up_to_id' => ['required', 'uuid'],
        ];
    }
}
