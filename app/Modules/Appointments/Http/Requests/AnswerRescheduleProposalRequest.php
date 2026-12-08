<?php

namespace App\Modules\Appointments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Accept, decline and withdraw: no body. Who the caller is to this appointment is judged on the locked row. */
final class AnswerRescheduleProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('appointments.reschedule') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
