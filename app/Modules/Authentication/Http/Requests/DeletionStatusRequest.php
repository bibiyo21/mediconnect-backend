<?php

namespace App\Modules\Authentication\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /auth/account/deletion-status: the random value the client sent with its deletion request. */
final class DeletionStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['receipt' => ['required', 'uuid:4']];
    }
}
