<?php

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Doctors\Enums\OnboardingStatus;
use App\Modules\Doctors\Jobs\ScanCredentialDocument;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Services\CredentialDocuments;
use App\Modules\Doctors\Services\DoctorOnboarding;
use App\Shared\Contracts\MalwareScanner;
use App\Shared\Malware\ScannerUnavailable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMalwareScanner;
use Tests\Support\RefusingQueue;

/*
 * Increment 2.8 security exit tests (phase-2-implementation-plan.md):
 * malicious upload rejected; licence documents never public; unscanned
 * files not downloadable. The scanner is faked here; ClamdScannerTest covers
 * the protocol and a live clamd was checked with the EICAR string.
 */

const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

beforeEach(function () {
    seed_roles();
    fake_messages();
    Storage::fake('documents');
    $this->scanner = new FakeMalwareScanner;
    app()->instance(MalwareScanner::class, $this->scanner);
});

function doctor_headers(): array
{
    $headers = signed_in(patient_account());
    app('auth')->forgetGuards(); // the test client caches the previous request's user
    test()->postJson('/api/v1/doctors', ['display_name' => 'Dr. Ana Santos', 'confirm_licensed' => true], $headers)->assertCreated();

    return $headers;
}

function upload(array $headers, string $contents = PDF, string $name = 'prc-id.pdf', string $type = 'PRC_ID'): TestResponse
{
    return test()->post('/api/v1/doctors/me/credentials', ['credential_type' => $type, 'file' => UploadedFile::fake()->createWithContent($name, $contents)], [...$headers, 'Accept' => 'application/json']);
}

function png(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

it('stores an upload encrypted in the private disk and marks it clean after the scan', function () {
    $headers = doctor_headers();

    $data = upload($headers)->assertCreated()->json('data');

    expect($data['scan_status'])->toBe('CLEAN')
        ->and($data['downloadable'])->toBeTrue()
        ->and($data['mime_type'])->toBe('application/pdf')
        ->and($data)->not->toHaveKey('file_path')->not->toHaveKey('sha256')->not->toHaveKey('scan_signature');
    $credential = DoctorCredential::findOrFail($data['id']);
    $raw = Storage::disk('documents')->get($credential->file_path);
    expect($raw)->not->toContain('%PDF')
        ->and(app(CredentialDocuments::class)->read($credential))->toBe(PDF)
        ->and($credential->file_path)->not->toContain('prc-id')
        ->and($this->scanner->calls)->toBe(1);
});

it('accepts PNG images', function () {
    expect(upload(doctor_headers(), png(), 'id.png')->assertCreated()->json('data.mime_type'))->toBe('image/png');
});

it('rejects files whose content is not an allowed type, whatever the name', function (string $contents, string $name) {
    upload(doctor_headers(), $contents, $name)->assertStatus(422)->assertJsonPath('errors.file.0', 'Upload a PDF, JPEG or PNG file.');
    expect(DoctorCredential::count())->toBe(0);
})->with([
    'executable named .pdf' => ["MZ\x90\x00\x03\x00\x00\x00\x04\x00", 'licence.pdf'],
    'text named .png' => ['just some text', 'licence.png'],
    'pdf named .exe' => [PDF, 'licence.exe'],
    'html named .pdf' => ['<html><script>alert(1)</script></html>', 'licence.pdf'],
]);

it('rejects files over the size limit', function () {
    config(['mediconnect.credentials.max_kilobytes' => 1]);
    upload(doctor_headers(), PDF.str_repeat('0', 4096))->assertStatus(422)->assertJsonValidationErrors('file');
});

it('quarantines an infected upload, deletes the object and raises a security event', function () {
    $headers = doctor_headers();

    $data = upload($headers, PDF.FakeMalwareScanner::EICAR)->assertCreated()->json('data');

    $credential = DoctorCredential::findOrFail($data['id']);
    expect($data['scan_status'])->toBe('QUARANTINED')
        ->and($data['downloadable'])->toBeFalse()
        ->and(Storage::disk('documents')->exists($credential->file_path))->toBeFalse()
        ->and($credential->scan_signature)->toBe('Eicar-Test-Signature')
        ->and(DB::table('security_events')->where('event_type', 'MALWARE_DETECTED')->exists())->toBeTrue();
    $this->getJson("/api/v1/doctors/me/credentials/{$data['id']}/download-url", $headers)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
});

it('keeps an unscanned file undownloadable', function () {
    Queue::fake();
    $headers = doctor_headers();

    $data = upload($headers)->assertCreated()->json('data');

    expect($data['scan_status'])->toBe('PENDING_SCAN')->and($data['downloadable'])->toBeFalse();
    Queue::assertPushed(ScanCredentialDocument::class, fn ($job) => $job->credentialId === $data['id']);
    $this->getJson("/api/v1/doctors/me/credentials/{$data['id']}/download-url", $headers)->assertStatus(409);
});

it('fails closed when the scanner is down: retries, then SCAN_FAILED, never downloadable', function () {
    Queue::fake();
    $headers = doctor_headers();
    $id = upload($headers)->assertCreated()->json('data.id');
    $job = new ScanCredentialDocument($id);
    $down = new FakeMalwareScanner(down: true);

    expect(fn () => $job->handle($down, app(CredentialDocuments::class), app(RecordsAudit::class), app(RecordsSecurityEvents::class)))->toThrow(ScannerUnavailable::class);
    expect(DoctorCredential::findOrFail($id)->scan_status->value)->toBe('PENDING_SCAN');

    $job->failed(new ScannerUnavailable('gave up'));
    expect(DoctorCredential::findOrFail($id)->scan_status->value)->toBe('SCAN_FAILED');
    $this->getJson("/api/v1/doctors/me/credentials/{$id}/download-url", $headers)->assertStatus(409);

    // A late retry cannot flip a decided document.
    $job->handle($this->scanner, app(CredentialDocuments::class), app(RecordsAudit::class), app(RecordsSecurityEvents::class));
    expect(DoctorCredential::findOrFail($id)->scan_status->value)->toBe('SCAN_FAILED');
});

it('downloads a clean file through a short-lived signed link with safe headers', function () {
    $headers = doctor_headers();
    $id = upload($headers)->assertCreated()->json('data.id');

    $link = $this->getJson("/api/v1/doctors/me/credentials/{$id}/download-url", $headers)->assertOk()->json('data');

    $response = $this->get($link['url'])->assertOk();
    expect($response->getContent())->toBe(PDF)
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(DB::table('audit_logs')->where('action', 'doctor.credential_downloaded')->where('subject_id', $id)->exists())->toBeTrue();
});

it('refuses tampered, re-targeted and expired links', function () {
    $headers = doctor_headers();
    $id = upload($headers)->assertCreated()->json('data.id');
    $url = $this->getJson("/api/v1/doctors/me/credentials/{$id}/download-url", $headers)->json('data.url');

    $this->get($url.'x')->assertForbidden();
    $this->get(preg_replace('/owner=[^&]+/', 'owner=00000000-0000-0000-0000-000000000000', $url))->assertForbidden();
    $this->travel(301)->seconds();
    $this->get($url)->assertForbidden();
});

it('refuses a link issued before the file was quarantined', function () {
    $headers = doctor_headers();
    $id = upload($headers)->assertCreated()->json('data.id');
    $url = $this->getJson("/api/v1/doctors/me/credentials/{$id}/download-url", $headers)->json('data.url');

    DoctorCredential::whereKey($id)->update(['scan_status' => 'QUARANTINED', 'scan_signature' => 'Late-Signature']);

    $this->get($url)->assertNotFound();
});

it("never shows one doctor another doctor's documents", function () {
    $owner = doctor_headers();
    $id = upload($owner)->assertCreated()->json('data.id');
    $other = doctor_headers();

    $this->getJson('/api/v1/doctors/me/credentials', $other)->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/doctors/me/credentials/{$id}/download-url", $other)->assertNotFound();
    $this->deleteJson("/api/v1/doctors/me/credentials/{$id}", [], $other)->assertNotFound();
    expect(DoctorCredential::whereKey($id)->exists())->toBeTrue();
});

it('needs a doctor profile and a signed-in user', function () {
    $this->getJson('/api/v1/doctors/me/credentials')->assertUnauthorized();
    $this->getJson('/api/v1/doctors/me/credentials', signed_in(patient_account()))->assertNotFound();
});

it('limits the number of documents per doctor', function () {
    config(['mediconnect.credentials.max_per_doctor' => 2]);
    $headers = doctor_headers();
    upload($headers)->assertCreated();
    upload($headers, PDF.'% second')->assertCreated();

    // Each a different file: the same one again is not a new document (m-4).
    upload($headers, PDF.'% third')->assertStatus(422)->assertJsonValidationErrors('file');
});

it('lets a doctor remove an unreviewed document before submitting', function () {
    $headers = doctor_headers();
    $id = upload($headers)->assertCreated()->json('data.id');
    $path = DoctorCredential::findOrFail($id)->file_path;

    $this->deleteJson("/api/v1/doctors/me/credentials/{$id}", [], $headers)->assertOk();

    expect(DoctorCredential::whereKey($id)->exists())->toBeFalse()
        ->and(DoctorCredential::withTrashed()->whereKey($id)->exists())->toBeTrue()
        ->and(Storage::disk('documents')->exists($path))->toBeFalse();
});

it('submits for review only with a licence number and a clean PRC ID', function () {
    Queue::fake();
    $headers = doctor_headers();

    $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertStatus(422)->assertJsonValidationErrors(['prc_license_number', 'credentials']);

    $this->patchJson('/api/v1/doctors/me', ['prc_license_number' => '0123456'], $headers)->assertOk();
    $id = upload($headers)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertStatus(422)->assertJsonValidationErrors('credentials');

    DoctorCredential::whereKey($id)->update(['scan_status' => 'CLEAN', 'scanned_at' => now()]);
    $data = $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertOk()->json('data');

    expect($data['onboarding_status'])->toBe('DOCUMENTS_SUBMITTED')
        ->and(collect($data['verification_history'])->pluck('to_status')->all())->toBe(['REGISTERED', 'DOCUMENTS_SUBMITTED']);
    $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertStatus(409);
});

it('does not accept a quarantined PRC ID for submission', function () {
    $headers = doctor_headers();
    $this->patchJson('/api/v1/doctors/me', ['prc_license_number' => '0123456'], $headers)->assertOk();
    upload($headers, PDF.FakeMalwareScanner::EICAR)->assertCreated();

    $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertStatus(422)->assertJsonValidationErrors('credentials');
});

it('locks documents while the profile is under review', function () {
    $headers = doctor_headers();
    $this->patchJson('/api/v1/doctors/me', ['prc_license_number' => '0123456'], $headers)->assertOk();
    $id = upload($headers)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/doctors/me/submit-for-review', [], $headers)->assertOk();

    // After submitting, a doctor may add a document but not remove one.
    upload($headers, PDF, 'board.pdf', 'SPECIALTY_BOARD')->assertCreated();
    $this->deleteJson("/api/v1/doctors/me/credentials/{$id}", [], $headers)->assertStatus(409);

    $profile = DoctorProfile::firstOrFail();
    app(DoctorOnboarding::class)->transition($profile, OnboardingStatus::UnderReview, null);
    upload($headers)->assertStatus(409);
});

/* Review mobile-credentials m-4 (the same file sent twice), m-7 (photo metadata) and the text when removal is closed. */

function photo(string $extra = ''): string
{
    $segment = fn (string $marker, string $body): string => $marker.pack('n', strlen($body) + 2).$body;
    $exif = "Exif\0\0MM".pack('nNn', 42, 8, 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0).'GPSLatitude 14.5995 HomeStreet';

    return "\xFF\xD8".$segment("\xFF\xE0", "JFIF\0\x01\x01\0\0\x01\0\x01\0\0").$segment("\xFF\xE1", $exif).$segment("\xFF\xE1", "http://ns.adobe.com/xap/1.0/\0<x>GPSLongitude</x>")
        .$segment("\xFF\xFE", 'taken at home').$segment("\xFF\xDB", "\0".str_repeat("\x01", 64))."\xFF\xDA".pack('n', 8)."\x01\x01\0\0\x3F\0".'pixels'.$extra."\xFF\xD9".'GPS in a trailer';
}

it('m-7: stores a photo without its place, comments and appended data, and keeps its orientation', function () {
    $headers = doctor_headers();

    $data = upload($headers, photo(), 'id.jpg')->assertCreated()->json('data');

    $stored = app(CredentialDocuments::class)->read(DoctorCredential::findOrFail($data['id']));
    expect($data['mime_type'])->toBe('image/jpeg')
        ->and($stored)->not->toContain('GPS')->not->toContain('HomeStreet')->not->toContain('taken at home')
        ->toContain('JFIF')->toContain('pixels')->toContain(pack('nnNnn', 0x0112, 3, 1, 6, 0))
        ->and($data['size_bytes'])->toBe(strlen($stored))
        ->and(DoctorCredential::findOrFail($data['id'])->sha256)->toBe(hash('sha256', $stored));
});

it('m-7: strips the text and EXIF chunks of a PNG', function () {
    $chunk = fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));
    $marked = substr(png(), 0, -12).$chunk('tEXt', "Comment\0GPSLatitude").$chunk('eXIf', 'GPSLongitude').substr(png(), -12).'GPS after the end';

    $id = upload(doctor_headers(), $marked, 'id.png')->assertCreated()->json('data.id');

    expect(app(CredentialDocuments::class)->read(DoctorCredential::findOrFail($id)))->toBe(png());
});

it('m-7: refuses a photo that cannot be read, so that nothing unchecked is stored', function () {
    upload(doctor_headers(), "\xFF\xD8\xFF\xE1\xFF\xFFExif\0\0GPSLatitude", 'id.jpg')->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'This image could not be read. Save it again or take a new photo.');

    expect(DoctorCredential::count())->toBe(0)->and(Storage::disk('documents')->allFiles())->toBe([]);
});

it('m-4: keeps one row and one stored file when the same file is sent twice', function (string $contents, string $name) {
    Queue::fake();
    $headers = doctor_headers();

    $first = upload($headers, $contents, $name)->assertCreated()->json('data.id');
    $second = upload($headers, $contents, $name)->assertCreated()->json('data.id');

    expect($second)->toBe($first)->and(DoctorCredential::count())->toBe(1)->and(Storage::disk('documents')->allFiles())->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'doctor.credential_uploaded')->count())->toBe(1);
    // Queued again while the first scan is still waiting (review book7 B-3): the job leaves a decided row alone.
    Queue::assertPushed(ScanCredentialDocument::class, 2);
})->with([[PDF, 'prc.pdf'], [fn () => photo(), 'prc.jpg']]);

it('m-4: stores the same file again when the first copy is of no use, or says something else', function () {
    $headers = doctor_headers();
    $first = upload($headers)->assertCreated()->json('data.id');
    upload($headers, type: 'DIPLOMA')->assertCreated();
    app('auth')->forgetGuards();
    $this->post('/api/v1/doctors/me/credentials', ['credential_type' => 'PRC_ID', 'expires_on' => '2030-01-31', 'file' => UploadedFile::fake()->createWithContent('prc.pdf', PDF)], [...$headers, 'Accept' => 'application/json'])->assertCreated();
    expect(DoctorCredential::count())->toBe(3);

    DoctorCredential::whereKey($first)->update(['status' => 'REJECTED']);
    expect(upload($headers)->assertCreated()->json('data.id'))->not->toBe($first);
    $infected = upload($headers, PDF.FakeMalwareScanner::EICAR)->assertCreated()->json('data.id');
    expect(upload($headers, PDF.FakeMalwareScanner::EICAR)->assertCreated()->json('data.id'))->not->toBe($infected);
});

it('m-4: says to remove a document only while one can be removed', function (string $state, string $message) {
    config(['mediconnect.credentials.max_per_doctor' => 1]);
    $headers = doctor_headers();
    upload($headers)->assertCreated();
    DB::table('doctor_profiles')->update(['onboarding_status' => $state]);

    upload($headers, PDF.'% another')->assertStatus(422)->assertJsonPath('errors.file.0', $message);
})->with([
    ['REGISTERED', 'You can keep up to 1 documents. Remove one first.'],
    ['DOCUMENTS_SUBMITTED', 'You can keep up to 1 documents. You cannot add more until the review is finished.'],
]);

/* Review book7 findings B-3 (a scan that was never queued) and B-5 (a photo crafted to cost memory and time). */

it('B-3: queues the scan again when the first try to queue it failed', function () {
    $headers = doctor_headers();
    $queue = RefusingQueue::install();
    $queue->refuse = [ScanCredentialDocument::class];
    upload($headers)->assertStatus(500);
    // The file and its row are saved; only the scan is missing.
    expect(DoctorCredential::sole()->scan_status->value)->toBe('PENDING_SCAN');
    config(['queue.default' => 'sync']);
    app('auth')->forgetGuards();

    upload($headers)->assertCreated()->assertJsonPath('data.scan_status', 'CLEAN');

    expect(DoctorCredential::count())->toBe(1)->and($this->scanner->calls)->toBe(1);
});

it('B-5: refuses a photo made of thousands of tiny segments, and keeps one with a few thousand', function () {
    $headers = doctor_headers();
    $crafted = fn (int $comments): string => "\xFF\xD8".str_repeat("\xFF\xFE\x00\x02", $comments)."\xFF\xDA".pack('n', 8)."\x01\x01\0\0\x3F\0".'pixels'."\xFF\xD9";

    upload($headers, $crafted(5001), 'id.jpg')->assertStatus(422)->assertJsonPath('errors.file.0', 'This image could not be read. Save it again or take a new photo.');
    expect(DoctorCredential::count())->toBe(0);
    app('auth')->forgetGuards();
    upload($headers, $crafted(4000), 'id.jpg')->assertCreated();
});
