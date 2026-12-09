<?php

namespace App\Modules\Reporting\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class OperationalReportRequest extends FormRequest
{
    public const TIMEZONE = 'Asia/Manila';

    public const MAX_DAYS = 92;

    public function authorize(): bool
    {
        return true; // `can:reports.view` on the route; ReportScope narrows the rows
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // First and last day of the period, both included, as Asia/Manila calendar days. At most 92 days.
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->start()->diffInDays($this->end()) > self::MAX_DAYS) {
                $validator->errors()->add('to', 'The period may not be longer than '.self::MAX_DAYS.' days.');
            }
        }];
    }

    /** First instant of the period. */
    public function start(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('from')->value(), self::TIMEZONE)->utc();
    }

    /** First instant after the period. */
    public function end(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('to')->value(), self::TIMEZONE)->addDay()->utc();
    }
}
