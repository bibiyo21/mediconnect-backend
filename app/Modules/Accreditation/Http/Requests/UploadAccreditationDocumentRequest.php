<?php

namespace App\Modules\Accreditation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** multipart/form-data. */
final class UploadAccreditationDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission, then the service's ownership and clinic checks
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::in(['ACCREDITATION_LETTER', 'AGREEMENT', 'OTHER'])],
            /** PDF, JPEG or PNG, checked by content as well as extension. */
            'file' => ['required', 'file', 'extensions:pdf,jpg,jpeg,png', 'mimetypes:'.implode(',', (array) config('mediconnect.credentials.mime_types')), 'max:'.(int) config('mediconnect.credentials.max_kilobytes')],
        ];
    }
}
