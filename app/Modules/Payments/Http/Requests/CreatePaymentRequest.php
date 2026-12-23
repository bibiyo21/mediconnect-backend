<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Authentication\Models\PersonalAccessToken;
use App\Modules\Payments\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.create') ?? false;
    }

    /** @return 'APP'|'WEB' */
    public function returnClient(): string
    {
        $client = $this->validated('client') ?? ($this->user()?->currentAccessToken() instanceof PersonalAccessToken ? 'APP' : 'WEB');

        return $client === 'WEB' ? 'WEB' : 'APP';
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'payable_type' => ['required', 'string', 'in:APPOINTMENT'],
            /** The appointment to pay for. The amount comes from it; any amount sent by a client is ignored. */
            'payable_id' => ['required', 'uuid'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            /** Which of your apps to return to after paying. The address itself is fixed on the server. Default: WEB for a browser session, APP otherwise. */
            'client' => ['sometimes', 'string', 'in:APP,WEB'],
        ];
    }
}
