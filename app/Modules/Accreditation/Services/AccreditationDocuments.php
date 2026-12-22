<?php

namespace App\Modules\Accreditation\Services;

use App\Modules\Accreditation\Jobs\ScanAccreditationDocument;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Evidence for an accreditation, handled like doctor credentials (D-36): content-checked, encrypted before the private disk, malware
 * scanned, readable only once CLEAN and only by a reviewer.
 */
final class AccreditationDocuments
{
    public function __construct(private readonly RecordsAudit $audit) {}

    public function store(User $user, string $locationId, string $accreditationId, UploadedFile $file, string $type): string
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! is_string($mime) || ! in_array($mime, (array) config('mediconnect.credentials.mime_types'), true)) {
            throw ValidationException::withMessages(['file' => ['Upload a PDF, JPEG or PNG file.']]);
        }
        $id = (string) Str::uuid7();
        $key = "hmo-accreditations/{$accreditationId}/{$id}.bin";

        DB::transaction(function () use ($user, $locationId, $accreditationId, $contents, $mime, $type, $id, $key) {
            $row = DB::table('hmo_clinic_accreditations')->where('id', $accreditationId)->where('clinic_location_id', $locationId)->lockForUpdate()->first()
                ?? throw HmoRefused::notFound('The accreditation');
            if ($row->verification_status !== 'PENDING') {
                throw new HmoRefused('accreditation_closed', 'Documents can be added only while the accreditation is pending.');
            }
            if (DB::table('hmo_accreditation_documents')->where('hmo_clinic_accreditation_id', $accreditationId)->count() >= (int) config('mediconnect.credentials.max_per_doctor')) {
                throw new HmoRefused('document_limit', 'This accreditation already has the most documents it can hold.');
            }
            $this->disk()->put($key, Crypt::encryptString($contents));
            DB::table('hmo_accreditation_documents')->insert([
                'id' => $id, 'hmo_clinic_accreditation_id' => $accreditationId, 'file_path' => $key, 'document_type' => $type, 'mime_type' => $mime,
                'size_bytes' => strlen($contents), 'uploaded_by' => $user->id, 'submitted_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('hmo.accreditation_document_uploaded', 'hmo_clinic_accreditation', $accreditationId, ['document_id' => $id]);
        });

        ScanAccreditationDocument::dispatch($id)->afterCommit();

        return $id;
    }

    /** @return array{contents: string, mime: string, name: string} only a CLEAN document; the read is audited */
    public function read(string $accreditationId, string $documentId): array
    {
        $doc = DB::table('hmo_accreditation_documents')->where('id', $documentId)->where('hmo_clinic_accreditation_id', $accreditationId)->first()
            ?? throw HmoRefused::notFound('The document');
        if ($doc->scan_status !== 'CLEAN') {
            throw new HmoRefused('document_not_available', 'This document has not passed the malware scan.');
        }
        $this->audit->record('hmo.accreditation_document_read', 'hmo_clinic_accreditation', $accreditationId, ['document_id' => $documentId]);
        $extension = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$doc->mime_type] ?? 'bin';

        return ['contents' => $this->contents((string) $doc->file_path), 'mime' => (string) $doc->mime_type, 'name' => "accreditation-{$documentId}.{$extension}"];
    }

    public function contents(string $path): string
    {
        return Crypt::decryptString((string) $this->disk()->get($path));
    }

    public function deleteObject(string $path): void
    {
        try {
            $this->disk()->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('mediconnect.credentials.disk'));
    }
}
