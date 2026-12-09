<?php

namespace App\Modules\Payments\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Change the platform commission rate. The permission and step-up run on the route; the lead time is checked again under lock in CommissionRuleAdmin. */
final class CreateCommissionRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:payments.commission.manage` and step-up on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The platform's share of each captured payment, in basis points (100 = 1.00%). A whole number from 0 to 10000. Above 3000 needs `confirm_high: true`. */
            'bps' => ['required', 'integer:strict', 'min:0', 'max:10000'],
            /** When the rate starts: an ISO 8601 time with an offset (`Z` or `+08:00`), at least 24 hours from now. Never applied backwards; payments already captured keep the rate they were charged. */
            'effective_from' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', 'date'],
            /** Why the rate changes. Kept with the rule and in the audit log. */
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            /** Must be exactly `true` when `bps` is above 3000 (30.00%). */
            'confirm_high' => ['sometimes', 'boolean:strict'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ((int) $this->input('bps') > (int) config('payments.commission.high_confirm_bps') && $this->input('confirm_high') !== true) {
                $validator->errors()->add('confirm_high', 'A rate above '.number_format((int) config('payments.commission.high_confirm_bps') / 100, 2).'% needs confirm_high: true.');
            }
            if ($this->effectiveFrom()->lessThan(CarbonImmutable::now()->addHours((int) config('payments.commission.min_lead_hours')))) {
                $validator->errors()->add('effective_from', 'A new rate must start at least '.(int) config('payments.commission.min_lead_hours').' hours from now. It is never applied backwards.');
            }
        }];
    }

    /** In UTC and whole seconds: a fraction is cut off, because the database stores whole seconds (CommissionRuleAdmin::create). */
    public function effectiveFrom(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->input('effective_from'))->utc()->startOfSecond();
    }
}
