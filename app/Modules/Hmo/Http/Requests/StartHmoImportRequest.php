<?php

namespace App\Modules\Hmo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class StartHmoImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `hmo.permission:hmos.import` on the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /** The register in the documented CSV template. */
            'file' => ['required', 'file', 'extensions:csv', 'mimetypes:text/csv,text/plain,application/csv', 'max:'.(int) config('hmo.import.max_kilobytes')],
            /** The publication date as the source states it. */
            'publication_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
        ];
    }

    public function upload(): UploadedFile
    {
        /** @var UploadedFile $file */
        $file = $this->file('file');

        return $file;
    }
}
