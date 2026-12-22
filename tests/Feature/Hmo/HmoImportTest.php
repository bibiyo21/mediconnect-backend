<?php

use App\Modules\Rbac\Enums\Role;
use App\Shared\Contracts\MalwareScanner;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMalwareScanner;

/* Official register import (§12.2). Every organization and licence number here is synthetic. */

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    Storage::fake((string) config('mediconnect.credentials.disk'));
    app()->instance(MalwareScanner::class, $this->scanner = new FakeMalwareScanner);
});

function imp_csv(array ...$rows): string
{
    return "legal_name,trade_name,certificate_of_authority_no\n".implode('', array_map(fn (array $r) => implode(',', array_pad($r, 3, ''))."\n", $rows));
}

function imp_upload(array $headers, string $contents, string $date = '2026-10-31', string $name = 'register.csv'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->post('/api/v1/admin/hmos/imports', ['file' => UploadedFile::fake()->createWithContent($name, $contents), 'publication_date' => $date], [...$headers, 'Accept' => 'application/json']);
}

function imp_rows(array $headers, string $batch, string $query = ''): array
{
    return hmo_call('GET', "admin/hmos/imports/{$batch}/records?per_page=100{$query}", $headers)->assertOk()->json('data');
}

function imp_decide(array $headers, string $batch, string $record, string $decision = 'APPROVE'): TestResponse
{
    return hmo_call('POST', "admin/hmos/imports/{$batch}/records/{$record}/decision", $headers, ['decision' => $decision]);
}

function imp_apply(array $headers, string $batch): TestResponse
{
    return hmo_call('POST', "admin/hmos/imports/{$batch}/apply", $headers);
}

function imp_import(array $headers, string $contents, string $date = '2026-10-31'): string
{
    $batch = imp_upload($headers, $contents, $date)->assertCreated()->json('data.id');
    foreach (imp_rows($headers, $batch, '&review_decision=PENDING') as $row) {
        if ($row['diff_type'] !== 'UNCHANGED') {
            imp_decide($headers, $batch, $row['id'])->assertOk();
        }
    }
    imp_apply($headers, $batch)->assertOk()->assertJsonPath('data.status', 'APPLIED');

    return $batch;
}

it('stages a diff, changes nothing until reviewed, then applies with provenance and search events', function () {
    [, $admin] = admin_session();
    $old = hmo_org('Bituin Health Plans', ['regulatory_status' => 'UNKNOWN']);

    $batch = imp_upload($admin, imp_csv(['Bituin Health Plans', '', 'TEST-CA-001'], ['Tala Care Incorporated', 'Tala', 'TEST-CA-002']))->assertCreated()
        ->assertJsonPath('data.status', 'IN_REVIEW')->assertJsonPath('data.counts.new', 1)->assertJsonPath('data.counts.changed', 1)->json('data.id');
    expect(DB::table('hmos')->count())->toBe(1)->and(DB::table('hmos')->value('ic_license_number'))->toBeNull();

    imp_apply($admin, $batch)->assertStatus(409)->assertJsonPath('reason_code', 'review_incomplete');
    [$changed, $new] = imp_rows($admin, $batch);
    expect($changed['current']['id'])->toBe($old)->and($new['current'])->toBeNull();
    imp_decide($admin, $batch, $changed['id'])->assertOk()->assertJsonPath('data.review_decision', 'APPROVE');
    imp_decide($admin, $batch, $new['id'])->assertOk();
    imp_apply($admin, $batch)->assertOk();

    $tala = DB::table('hmos')->where('canonical_name', 'Tala')->first();
    expect($tala->legal_name)->toBe('Tala Care Incorporated')->and($tala->verification_status)->toBe('VERIFIED')->and($tala->source_date)->toBe('2026-10-31')
        ->and($tala->source_reference)->toContain($batch)->and($tala->regulatory_status)->toBe('WITH_CERTIFICATE_OF_AUTHORITY')
        ->and(DB::table('hmos')->where('id', $old)->value('ic_license_number'))->toBe('TEST-CA-001')
        ->and(DB::table('hmo_data_sources')->where('is_authoritative', true)->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('event_type', 'hmos.directory_changed')->where('aggregate_id', $tala->id)->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'hmo.import_applied')->exists())->toBeTrue();
    imp_apply($admin, $batch)->assertStatus(409)->assertJsonPath('reason_code', 'import_closed');
});

it('returns the same batch for the same file, and marks a removed organization NOT_LISTED without deleting it', function () {
    [, $admin] = admin_session();
    $first = imp_csv(['Tala Care Inc', '', 'TEST-CA-002'], ['Sinag Health Inc', '', 'TEST-CA-003']);
    $batch = imp_import($admin, $first);
    imp_upload($admin, $first)->assertOk()->assertJsonPath('data.id', $batch);

    $next = imp_upload($admin, imp_csv(['Tala Care Inc', '', 'TEST-CA-002']), '2026-11-30')->assertCreated()
        ->assertJsonPath('data.counts.unchanged', 1)->assertJsonPath('data.counts.removed', 1)->json('data.id');
    $removed = imp_rows($admin, $next, '&diff_type=REMOVED')[0];
    expect($removed['row_number'])->toBeNull();
    imp_decide($admin, $next, $removed['id'])->assertOk();
    imp_apply($admin, $next)->assertOk();

    $sinag = DB::table('hmos')->where('ic_license_number', 'TEST-CA-003')->first();
    expect($sinag->regulatory_status)->toBe('NOT_LISTED')->and($sinag->status)->toBe('ACTIVE')->and($sinag->verification_status)->toBe('VERIFIED');
});

it('keeps a rejected row out, and lets an abandoned file be uploaded again', function () {
    [, $admin] = admin_session();
    $csv = imp_csv(['Tala Care Inc']);
    $batch = imp_upload($admin, $csv)->json('data.id');
    imp_decide($admin, $batch, imp_rows($admin, $batch)[0]['id'], 'REJECT')->assertOk();
    hmo_call('POST', "admin/hmos/imports/{$batch}/abandon", $admin)->assertOk()->assertJsonPath('data.status', 'ABANDONED');

    $again = imp_upload($admin, $csv)->assertCreated()->json('data.id');
    imp_decide($admin, $again, imp_rows($admin, $again)[0]['id'], 'REJECT')->assertOk();
    imp_apply($admin, $again)->assertOk();
    expect($again)->not->toBe($batch)->and(DB::table('hmos')->count())->toBe(0);
});

it('blocks approval of duplicate and ambiguous rows, and of a row with nothing to decide', function () {
    [, $admin] = admin_session();
    hmo_org('Lakan Care', ['regulatory_status' => 'WITH_CERTIFICATE_OF_AUTHORITY']);
    hmo_org('Amihan Care', ['ic_license_number' => 'TEST-CA-009']);
    hmo_org('Habagat Care', ['ic_license_number' => 'TEST-CA-009']);

    $batch = imp_upload($admin, imp_csv(['Tala Care Inc'], ['Tala Care Inc'], ['Some Name Inc', '', 'TEST-CA-009'], ['Lakan Care']))->assertCreated()->assertJsonPath('data.counts.invalid', 3)->json('data.id');
    [$a, $b, $ambiguous, $unchanged] = imp_rows($admin, $batch);
    expect($a['validation_errors'])->toBe(['duplicate_in_file'])->and($b['validation_errors'])->toBe(['duplicate_in_file'])->and($ambiguous['validation_errors'])->toBe(['ambiguous_match']);
    imp_decide($admin, $batch, $a['id'])->assertStatus(409)->assertJsonPath('reason_code', 'record_invalid');
    imp_decide($admin, $batch, $unchanged['id'])->assertStatus(409)->assertJsonPath('reason_code', 'nothing_to_decide');
});

it('follows a merge and proposes nothing for the organization the old one became', function () {
    [, $admin] = admin_session();
    $source = hmo_org('Lumang Care', ['ic_license_number' => 'TEST-CA-010']);
    $destination = hmo_org('Bagong Care', ['ic_license_number' => 'TEST-CA-011']);
    hmo_call('POST', "admin/hmos/{$source}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => 'Same organization under an old name'])->assertOk();

    $batch = imp_upload($admin, imp_csv(['Lumang Care', '', 'TEST-CA-010']))->assertCreated()->assertJsonPath('data.counts.unchanged', 1)->json('data.id');
    $row = imp_rows($admin, $batch)[0];
    expect($row['current']['id'])->toBe($destination)->and($row['validation_errors'])->toBe(['matched_through_merge']);
});

it('refuses to apply over a directory that changed after review, and an older publication', function () {
    [, $admin] = admin_session();
    $old = hmo_org('Bituin Health Plans', ['regulatory_status' => 'UNKNOWN']);
    $batch = imp_upload($admin, imp_csv(['Bituin Health Plans'], ['Tala Care Inc']))->json('data.id');
    foreach (imp_rows($admin, $batch) as $row) {
        imp_decide($admin, $batch, $row['id'])->assertOk();
    }
    DB::table('hmos')->where('id', $old)->update(['updated_at' => now()->addMinute()]);
    imp_apply($admin, $batch)->assertStatus(409)->assertJsonPath('reason_code', 'import_stale');

    DB::table('hmos')->where('id', $old)->update(['updated_at' => now()->subDay()]);
    hmo_org('Tala Care Inc');
    imp_apply($admin, $batch)->assertStatus(409)->assertJsonPath('reason_code', 'import_stale');
    expect(DB::table('hmos')->count())->toBe(2);

    imp_import($admin, imp_csv(['Sinag Health Inc']), '2026-11-30');
    imp_apply($admin, $batch)->assertStatus(409)->assertJsonPath('reason_code', 'import_outdated');
});

it('rejects bad files, malware and an unreachable scanner, storing nothing', function () {
    [$user, $admin] = admin_session();
    $good = imp_csv(['Tala Care Inc']);

    imp_upload($admin, $good, name: 'register.xlsx')->assertStatus(422);
    imp_upload($admin, "name,license\nTala,1\n")->assertStatus(422);
    imp_upload($admin, "legal_name\n")->assertStatus(422);
    imp_upload($admin, "legal_name\nTala\0Care\n")->assertStatus(422);
    imp_upload($admin, $good, now()->addDay()->toDateString())->assertStatus(422);
    imp_upload($admin, $good.'"'.FakeMalwareScanner::EICAR.'",,'."\n")->assertStatus(422);
    $this->scanner->down = true; // the same instance: the test client keeps the resolved controller
    imp_upload($admin, $good)->assertStatus(503);

    expect(DB::table('hmo_import_batches')->count())->toBe(0)->and(Storage::disk((string) config('mediconnect.credentials.disk'))->allFiles())->toBe([])
        ->and(DB::table('security_events')->where('user_id', $user->id)->where('event_type', 'MALWARE_DETECTED')->exists())->toBeTrue();
});

it('stores the file encrypted', function () {
    [, $admin] = admin_session();
    imp_upload($admin, imp_csv(['Tala Care Inc']))->assertCreated();
    $disk = Storage::disk((string) config('mediconnect.credentials.disk'));

    expect($disk->get($disk->allFiles()[0]))->not->toContain('Tala');
});

it('needs hmos.import on every route and a fresh step-up to apply', function () {
    [, $admin] = admin_session();
    $batch = imp_upload($admin, imp_csv(['Tala Care Inc']))->json('data.id');
    $record = imp_rows($admin, $batch)[0]['id'];
    imp_decide($admin, $batch, $record)->assertOk();

    [, $patient] = hmo_patient();
    [, $medical] = admin_session(Role::MedicalAdmin);
    foreach ([$patient, $medical] as $headers) {
        hmo_call('GET', 'admin/hmos/imports', $headers)->assertForbidden();
        imp_upload($headers, imp_csv(['Sinag Inc']))->assertForbidden();
        hmo_call('GET', "admin/hmos/imports/{$batch}", $headers)->assertForbidden();
        hmo_call('GET', "admin/hmos/imports/{$batch}/records", $headers)->assertForbidden();
        imp_decide($headers, $batch, $record, 'REJECT')->assertForbidden();
        imp_apply($headers, $batch)->assertForbidden();
        hmo_call('POST', "admin/hmos/imports/{$batch}/abandon", $headers)->assertForbidden();
    }
    [, $weak] = admin_session(stepUp: false);
    imp_apply($weak, $batch)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
    imp_apply($admin, (string) Str::uuid7())->assertNotFound();
    expect(DB::table('hmos')->count())->toBe(0);
});

it('stages from the command line only for a holder of hmos.import', function () {
    $path = tempnam(sys_get_temp_dir(), 'imp');
    file_put_contents($path, imp_csv(['Tala Care Inc']));

    $this->artisan('hmo:import', ['file' => $path, '--published' => '2026-10-31', '--by' => account(Role::Patient)->email])->assertFailed();
    $this->artisan('hmo:import', ['file' => $path, '--published' => '2026-10-31', '--by' => account(Role::Admin)->email])->assertSuccessful();

    expect(DB::table('hmo_import_batches')->value('status'))->toBe('IN_REVIEW')->and(DB::table('hmos')->count())->toBe(0);
});

it('seeds the §12.3 names once, unlinked and unverified', function () {
    $this->artisan('hmo:seed-alias-candidates')->assertSuccessful();
    $count = DB::table('hmo_aliases')->count();
    $this->artisan('hmo:seed-alias-candidates')->assertSuccessful();

    expect($count)->toBeGreaterThanOrEqual(13)->and(DB::table('hmo_aliases')->count())->toBe($count)
        ->and(DB::table('hmo_aliases')->whereNotNull('hmo_id')->orWhere('verification_status', '<>', 'PENDING')->count())->toBe(0);
});

it('marks a merged side of a duplicate pair', function () {
    [, $admin] = admin_session();
    $source = hmo_org('Sinag Care Inc');
    $destination = hmo_org('Sinag Care Corp');
    $this->artisan('hmo:scan-duplicates')->assertSuccessful();
    hmo_call('POST', "admin/hmos/{$source}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => 'Same organization under an old name'])->assertOk();

    $pair = hmo_call('GET', 'admin/hmos/duplicates?status=RESOLVED', $admin)->assertOk()->json('data.0');
    expect([$pair['source']['merged'], $pair['candidate']['merged']])->toEqualCanonicalizing([true, false]);
});
