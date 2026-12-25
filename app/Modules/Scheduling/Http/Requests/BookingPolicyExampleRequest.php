<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Services\BookingPolicyAccess;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /clinics/{clinicId}/booking-policies/example. The settings and their limits are those of a save; nothing is stored. */
final class BookingPolicyExampleRequest extends FormRequest
{
    private const KEYS = ['scope_type', 'scope_id', 'consultation_fee', 'follow_up', 'settings'];

    /** Access is checked before validation, as for a save. */
    public function authorize(BookingPolicyAccess $access): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            return false;
        }
        $access->locations($user, (string) $this->route('clinicId'));

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'scope_type' => ['required', 'string', Rule::in(['CLINIC_LOCATION', 'SERVICE_MODE'])],
            'scope_id' => ['required', 'uuid'],
            /** A sample consultation fee in centavos, within the limits of a service fee. */
            'consultation_fee' => ['required', 'integer', 'min:0', 'max:100000000'],
            /** true: a returning patient who qualifies for the follow-up rule. */
            'follow_up' => ['sometimes', 'boolean'],
            /** Unsaved settings from the form, as a save would send them: they replace the scope's own. Leave out to use the saved ones. */
            'settings' => ['sometimes', 'array'],
            ...UpdateBookingPolicyRequest::settingRules('settings.'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (array_diff(array_keys($this->all()), self::KEYS) as $key) {
                $v->errors()->add((string) $key, 'This field is not supported.');
            }
            $settings = $this->input('settings');
            foreach (is_array($settings) ? array_diff(array_keys($settings), UpdateBookingPolicyRequest::settingKeys()) : [] as $key) {
                $v->errors()->add("settings.{$key}", 'This setting is not supported.');
            }
        });
    }

    /** @return array<string, mixed>|null the unsaved settings, typed; null to use the saved ones */
    public function proposed(): ?array
    {
        return $this->has('settings') ? UpdateBookingPolicyRequest::typed((array) ($this->validated()['settings'] ?? [])) : null;
    }
}
