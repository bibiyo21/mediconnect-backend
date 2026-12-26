<?php

namespace App\Modules\Payments\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** The filters of the clinic-payment list. `from` and `to` are Asia/Manila calendar days, both included. */
final class ListClinicPaymentsRequest extends FormRequest
{
    private const TIMEZONE = 'Asia/Manila';

    public function authorize(): bool
    {
        return true; // `can:payments.view` on the route; ClinicPaymentLists narrows to global or the caller's own locations
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // `recorded` (default): live records, by recording date. `voided`: voided records, by void date. `missing`: visits to follow up, by visit date.
            // `balance_due`: self-pay visits with money still to collect at the clinic, by visit date.
            'view' => ['sometimes', 'string', 'in:recorded,voided,missing,balance_due'],
            'clinic_id' => ['sometimes', 'uuid'],
            // First day of the period, an Asia/Manila calendar day, included.
            'from' => ['sometimes', 'string', 'date_format:Y-m-d'],
            // Last day of the period, an Asia/Manila calendar day, included.
            'to' => ['sometimes', 'string', 'date_format:Y-m-d', ...($this->filled('from') ? ['after_or_equal:from'] : [])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** First instant of the period, null when open. */
    public function start(): ?CarbonImmutable
    {
        $from = $this->validated('from');

        return $from === null ? null : CarbonImmutable::parse((string) $from, self::TIMEZONE)->utc();
    }

    /** First instant after the period, null when open. */
    public function end(): ?CarbonImmutable
    {
        $to = $this->validated('to');

        return $to === null ? null : CarbonImmutable::parse((string) $to, self::TIMEZONE)->addDay()->utc();
    }
}
