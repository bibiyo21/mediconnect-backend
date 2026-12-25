<?php

namespace App\Modules\Appointments\Http\Requests;

use App\Modules\Appointments\Enums\FeeWaiverReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A staff waiver: a listed reason, never free text. Whether the caller manages this appointment's location is judged on the locked row. */
final class WaiveFeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.waive_fee') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reason_code' => ['required', 'string', Rule::enum(FeeWaiverReason::class)]];
    }
}
