<?php

namespace App\Modules\Doctors\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\CredentialType;
use App\Modules\Doctors\Enums\OnboardingStatus;
use App\Modules\Doctors\Enums\ScanStatus;
use App\Modules\Doctors\Exceptions\CredentialNotAvailable;
use App\Modules\Doctors\Jobs\ScanCredentialDocument;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Shared\Images\ImageMetadata;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores, reads and removes credential documents (increment 2.8, D-36).
 *
 * Files are encrypted with the application key before they leave the API, so
 * the object store never holds a readable copy whatever its own encryption
 * settings. Every new file is PENDING_SCAN until the scan job decides. A photo
 * is stored without its metadata (the place it was taken among it), for every
 * client alike; a PDF is stored as sent.
 */
final class CredentialDocuments
{
    /** Profile states in which a doctor may add documents. */
    private const UPLOAD_STATES = [OnboardingStatus::Registered, OnboardingStatus::DocumentsSubmitted, OnboardingStatus::Rejected];

    /** Profile states in which a doctor may remove an unreviewed document. */
    private const REMOVE_STATES = [OnboardingStatus::Registered, OnboardingStatus::Rejected];

    public function __construct(private readonly RecordsAudit $audit) {}

    public function store(DoctorProfile $profile, UploadedFile $file, CredentialType $type, ?string $expiresOn): DoctorCredential
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $mime = self::sniff($contents);
        $contents = ImageMetadata::strip($contents, $mime)
            ?? throw ValidationException::withMessages(['file' => ['This image could not be read. Save it again or take a new photo.']]);
        $sha256 = hash('sha256', $contents);
        $key = 'credentials/'.$profile->id.'/'.Str::uuid7()->toString().'.bin';

        $credential = DB::transaction(function () use ($profile, $file, $type, $expiresOn, $contents, $mime, $sha256, $key) {
            // Serialise uploads per doctor so the count limit holds under concurrency.
            /** @var DoctorProfile $locked */
            $locked = DoctorProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->onboarding_status, self::UPLOAD_STATES, true)) {
                throw CredentialNotAvailable::locked();
            }
            // Sent again after an answer that never arrived: the same file for the same thing is the row it already made.
            $same = $this->waitingCopy($locked->id, $type, $expiresOn, $sha256);
            if ($same !== null) {
                return $same;
            }
            $max = (int) config('mediconnect.credentials.max_per_doctor');
            if (DoctorCredential::where('doctor_profile_id', $locked->id)->count() >= $max) {
                $then = in_array($locked->onboarding_status, self::REMOVE_STATES, true) ? 'Remove one first.' : 'You cannot add more until the review is finished.';
                throw ValidationException::withMessages(['file' => ["You can keep up to {$max} documents. {$then}"]]);
            }

            $this->disk()->put($key, Crypt::encryptString($contents));

            $credential = new DoctorCredential;
            $credential->forceFill([
                'doctor_profile_id' => $locked->id,
                'credential_type' => $type,
                'file_path' => $key,
                'original_filename' => self::displayName($file->getClientOriginalName()),
                'mime_type' => $mime,
                'size_bytes' => strlen($contents),
                'sha256' => $sha256,
                'expires_on' => $expiresOn,
            ])->save();
            $this->audit->record('doctor.credential_uploaded', 'doctor_credential', $credential->id, ['credential_type' => $type->value]);

            return $credential;
        });

        // Also for a row still waiting: the queue may have refused the first try, and the job leaves a decided row alone (review book7 B-3).
        if ($credential->wasRecentlyCreated || $credential->scan_status === ScanStatus::PendingScan) {
            ScanCredentialDocument::dispatch($credential->id)->afterCommit();
        }

        return $credential;
    }

    /** The doctor's unreviewed row of this very file, still being scanned or found clean; one that was refused can be sent again. */
    private function waitingCopy(string $profileId, CredentialType $type, ?string $expiresOn, string $sha256): ?DoctorCredential
    {
        return DoctorCredential::where('doctor_profile_id', $profileId)->where('credential_type', $type->value)->where('sha256', $sha256)
            ->where('status', CredentialStatus::Submitted->value)->whereIn('scan_status', [ScanStatus::PendingScan->value, ScanStatus::Clean->value])
            ->when($expiresOn === null, fn ($q) => $q->whereNull('expires_on'), fn ($q) => $q->whereDate('expires_on', (string) $expiresOn))
            ->orderBy('created_at')->first();
    }

    /** Decrypted file contents. */
    public function read(DoctorCredential $credential): string
    {
        return Crypt::decryptString((string) $this->disk()->get($credential->file_path));
    }

    public function remove(DoctorCredential $credential): void
    {
        DB::transaction(function () use ($credential) {
            /** @var DoctorProfile $profile */
            $profile = DoctorProfile::whereKey($credential->doctor_profile_id)->lockForUpdate()->firstOrFail();
            if (! in_array($profile->onboarding_status, self::REMOVE_STATES, true)) {
                throw CredentialNotAvailable::locked();
            }
            // A rejected document may be replaced; an accepted one is evidence for the decision.
            if ($credential->status === CredentialStatus::Accepted) {
                throw CredentialNotAvailable::reviewed();
            }
            $credential->delete();
            $this->audit->record('doctor.credential_removed', 'doctor_credential', $credential->id);
        });
        $this->deleteObject($credential);
    }

    /** Removes the stored object; the row (soft-deleted or quarantined) keeps the history. */
    public function deleteObject(DoctorCredential $credential): void
    {
        try {
            $this->disk()->delete($credential->file_path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Content-sniffed MIME type; the request already refused anything outside the allow-list. */
    public static function sniff(string $contents): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! is_string($mime) || ! in_array($mime, (array) config('mediconnect.credentials.mime_types'), true)) {
            throw ValidationException::withMessages(['file' => ['Upload a PDF, JPEG or PNG file.']]);
        }

        return $mime;
    }

    /** A safe display name: no path, no control characters, at most 120 characters. */
    public static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        $name = trim($name);

        return mb_substr($name !== '' ? $name : 'document', 0, 120);
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('mediconnect.credentials.disk'));
    }
}
