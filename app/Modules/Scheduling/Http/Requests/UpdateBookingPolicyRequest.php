<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Services\BookingPolicyAccess;
use App\Modules\Users\Models\User;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT /clinics/{clinicId}/booking-policies. The settings sent replace the scope's settings; one left out is not set and inherits. The API
 * refuses what the database allows: a non-deductible fee (D-47) and a DOCTOR or PLATFORM row. Unknown keys are refused.
 */
final class UpdateBookingPolicyRequest extends FormRequest
{
    private const KEYS = [
        'scope_type', 'scope_id', 'expected_version', 'approval_mode', 'pay_at_clinic', 'desk_methods', 'cancellation_rule',
        'reservation_fee_type', 'reservation_fee_amount', 'reservation_fee_basis_points', 'reservation_fee_deductible',
        'followup_rule', 'followup_basis_points', 'followup_applies_to', 'followup_scope', 'followup_window_days',
    ];

    /** Access is checked before validation, so someone without standing learns nothing from validation errors. */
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
        $fee = 'reservation_fee_type,FIXED,PERCENT';
        $followup = 'followup_rule,REDUCED,WAIVED';

        return [
            /** A location, or one service mode (doctor, service and location) of this clinic. */
            'scope_type' => ['required', 'string', Rule::in(['CLINIC_LOCATION', 'SERVICE_MODE'])],
            'scope_id' => ['required', 'uuid'],
            /** The version read last; 0 when the scope has none. A different current version is 409. */
            'expected_version' => ['required', 'integer', 'min:0'],
            'approval_mode' => ['nullable', 'string', Rule::in(['AUTO', 'MANUAL'])],
            'pay_at_clinic' => ['nullable', 'boolean'],
            'desk_methods' => ['nullable', 'array', 'min:1'],
            'desk_methods.*' => ['string', 'distinct', Rule::in(['CASH', 'CARD', 'BANK_TRANSFER', 'OTHER'])],
            /** DEADLINE is accepted only where the hours are already set; they cannot be set here yet. */
            'cancellation_rule' => ['nullable', 'string', Rule::in(['FREE', 'DEADLINE', 'NON_REFUNDABLE'])],
            'reservation_fee_type' => ['nullable', 'string', Rule::in(['NONE', 'FIXED', 'PERCENT'])],
            /** Centavos. */
            'reservation_fee_amount' => ['nullable', 'integer', 'min:1', 'max:100000000', 'required_if:reservation_fee_type,FIXED', 'prohibited_unless:reservation_fee_type,FIXED'],
            /** 2000 = 20% of the consultation fee. */
            'reservation_fee_basis_points' => ['nullable', 'integer', 'min:1', 'max:10000', 'required_if:reservation_fee_type,PERCENT', 'prohibited_unless:reservation_fee_type,PERCENT'],
            /** Must be true: a fee on top of the consultation fee is not available yet. */
            'reservation_fee_deductible' => ['nullable', 'boolean', "required_if:{$fee}", "prohibited_unless:{$fee}", $this->deductibleOnly(...)],
            'followup_rule' => ['nullable', 'string', Rule::in(['STANDARD', 'REDUCED', 'WAIVED'])],
            /** The share of the reservation fee a follow-up pays. */
            'followup_basis_points' => ['nullable', 'integer', 'min:1', 'max:10000', 'required_if:followup_rule,REDUCED', 'prohibited_unless:followup_rule,REDUCED'],
            'followup_applies_to' => ['nullable', 'string', Rule::in(['FOLLOW_UP_SERVICES', 'ANY_SERVICE']), "required_if:{$followup}", "prohibited_unless:{$followup}"],
            'followup_scope' => ['nullable', 'string', Rule::in(['DOCTOR', 'CLINIC']), "required_if:{$followup}", "prohibited_unless:{$followup}"],
            /** Days; empty means any earlier visit. */
            'followup_window_days' => ['nullable', 'integer', 'min:1', 'max:3650', "prohibited_unless:{$followup}"],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            foreach (array_diff(array_keys($this->all()), self::KEYS) as $key) {
                $v->errors()->add((string) $key, 'This setting is not supported.');
            }
        });
    }

    /** @return array<string, mixed> the settings sent, typed */
    public function settings(): array
    {
        $settings = array_diff_key($this->validated(), array_flip(['scope_type', 'scope_id', 'expected_version']));
        foreach ($settings as $name => $value) {
            $settings[$name] = match (true) {
                $value === null => null,
                in_array($name, ['pay_at_clinic', 'reservation_fee_deductible'], true) => $this->boolean($name),
                in_array($name, ['reservation_fee_amount', 'reservation_fee_basis_points', 'followup_basis_points', 'followup_window_days'], true) => $this->integer($name),
                $name === 'desk_methods' => array_values((array) $value),
                default => $value,
            };
        }

        return $settings;
    }

    private function deductibleOnly(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && ! $this->boolean($attribute)) {
            $fail('A reservation fee must be part of the consultation fee; an extra charge is not available yet.');
        }
    }
}
