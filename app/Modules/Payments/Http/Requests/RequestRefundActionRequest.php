<?php

namespace App\Modules\Payments\Http\Requests;

use App\Modules\Payments\Services\FinanceActions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Ask for a two-person action (D-10e, D-10f, D-10g). `multipart/form-data` for a manual return, which carries its proof. */
final class RequestRefundActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `can:refunds.approve` and step-up on the route; maker-checker in FinanceActions
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $manual = 'required_if:action,'.FinanceActions::MANUAL_RETURN;
        $only = 'prohibited_unless:action,'.FinanceActions::MANUAL_RETURN;
        $outside = [FinanceActions::MANUAL_RETURN, FinanceActions::HANDLED_OUTSIDE];
        $traced = ['required_if:action,'.implode(',', $outside), 'prohibited_unless:action,'.implode(',', $outside)];

        return [
            'action' => ['required', 'string', Rule::in([FinanceActions::CLOSE, FinanceActions::RESEND, FinanceActions::MANUAL_RETURN, FinanceActions::HANDLED_OUTSIDE])],
            /** What you checked with the provider, or why. */
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            /** How the money went back. */
            'method' => [$manual, $only, 'string', Rule::in(FinanceActions::METHODS)],
            /** The bank's or wallet's transaction reference; for `HANDLED_OUTSIDE`, the outside record of how it was settled. */
            'reference' => [...$traced, 'string', 'min:3', 'max:100'],
            /** The day the money was sent, or the matter was settled outside (YYYY-MM-DD, Asia/Manila), not in the future. */
            'returned_on' => [...$traced, 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
            /** PDF, JPEG or PNG, checked by content as well as extension. */
            'proof' => [$manual, $only, 'file', 'extensions:pdf,jpg,jpeg,png', 'mimetypes:'.implode(',', (array) config('mediconnect.credentials.mime_types')), 'max:'.(int) config('mediconnect.credentials.max_kilobytes')],
        ];
    }
}
