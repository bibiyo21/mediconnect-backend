<?php

namespace App\Modules\Notifications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RegisterDeviceTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the device is taken from the signed-in session, never from the client
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', 'in:FCM,APNS'],
            // Printable ASCII without spaces: every FCM and APNs token is.
            'token' => ['required', 'string', 'min:8', 'max:512', 'regex:/^[\x21-\x7E]+\z/'],
        ];
    }
}
