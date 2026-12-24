<?php

use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Rbac\Enums\Role;
use App\Shared\Contracts\MalwareScanner;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeMalwareScanner;

/* Plans, doctor acceptance and clinic accreditation with their verification workflows (§12.6, §12.8, §12.9; D-29). */

beforeEach(function () {
    $this->seed(RbacSeeder::class);
    Storage::fake((string) config('mediconnect.credentials.disk'));
    app()->instance(MalwareScanner::class, new FakeMalwareScanner);
});

it('shows patients only verified plans of listed organizations; benefits need a source', function () {
    [, $admin] = admin_session();
    [, $patient] = hmo_patient();
    $hmo = hmo_org('Bituin Health Plans');
    hmo_org('Draft Sample Care', ['verification_status' => 'UNVERIFIED']);

    hmo_call('POST', "admin/hmos/{$hmo}/plans", $admin, ['plan_name' => 'Gold', 'verification_status' => 'VERIFIED'])->assertStatus(422);
    $plan = hmo_call('POST', "admin/hmos/{$hmo}/plans", $admin, ['plan_name' => 'Gold', 'plan_code' => 'G1'])->assertStatus(201)->json('data.id');
    hmo_call('POST', "admin/hmos/{$hmo}/plans", $admin, ['plan_name' => 'Gold 2', 'plan_code' => 'G1'])->assertStatus(409)->assertJsonPath('reason_code', 'plan_code_conflict');
    hmo_call('GET', "hmos/{$hmo}/plans", $patient)->assertOk()->assertJsonCount(0, 'data');
    hmo_call('PATCH', "admin/hmos/{$hmo}/plans/{$plan}", $admin, ['effective_until' => '2099-12-31'])->assertOk()->assertJsonPath('data.effective_until', '2099-12-31');

    hmo_call('POST', "admin/hmos/{$hmo}/plans/{$plan}/benefits", $admin, ['benefit_type' => 'CONSULT', 'description' => 'Sample'])->assertStatus(422);
    $benefit = hmo_call('POST', "admin/hmos/{$hmo}/plans/{$plan}/benefits", $admin, ['benefit_type' => 'CONSULT', 'description' => 'Sample', 'source_reference' => 'Synthetic brochure'])->assertStatus(201)->json('data.benefits.0.id');
    hmo_call('PATCH', "admin/hmos/{$hmo}/plans/{$plan}", $admin, ['verification_status' => 'VERIFIED', 'source_reference' => 'Synthetic brochure'])->assertOk();

    hmo_call('GET', "hmos/{$hmo}/plans", $patient)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.benefits.0.benefit_type', 'CONSULT');
    hmo_call('GET', 'hmos?include=plans', $patient)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.plans.0.name', 'Gold');
    hmo_call('DELETE', "admin/hmos/{$hmo}/plans/{$plan}/benefits/{$benefit}", $admin)->assertOk();
    hmo_call('POST', "admin/hmos/{$hmo}/plans", $patient, ['plan_name' => 'Mine'])->assertStatus(403);
});

it('never shows unverified acceptance publicly and lets only an unrelated administrator verify it', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$doctor, $doctorHeaders] = verified_doctor(status: 'ACTIVE');
    assign($clinic, $location, $manager, $doctorHeaders);
    [, $admin] = admin_session();
    $hmo = hmo_org();
    $path = "doctors/{$doctor->id}/accepted-hmos";
    $online = ['hmo_id' => $hmo, 'consultation_type' => 'ONLINE', 'effective_from' => now('Asia/Manila')->toDateString()];

    $id = hmo_call('POST', $path, $doctorHeaders, $online)->assertStatus(201)->assertJsonPath('data.verification_status', 'SELF_REPORTED')->json('data.id');
    hmo_call('POST', $path, $doctorHeaders, $online)->assertStatus(409)->assertJsonPath('reason_code', 'acceptance_exists');
    hmo_call('GET', $path, [])->assertOk()->assertJsonCount(0, 'data');
    hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/verify", $doctorHeaders)->assertStatus(403);
    hmo_call('GET', 'admin/hmo-reviews/acceptances', $admin)->assertOk()->assertJsonCount(1, 'data');
    hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/verify", $admin)->assertOk();
    hmo_call('GET', $path, [])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.hmo.id', $hmo)->assertJsonMissingPath('data.0.verification_status');

    DB::table('hmos')->where('id', $hmo)->update(['verification_status' => 'PENDING', 'verified_at' => null, 'verified_by' => null]);
    hmo_call('GET', $path, [])->assertJsonCount(0, 'data');
    DB::table('hmos')->where('id', $hmo)->update(['verification_status' => 'VERIFIED', 'verified_at' => now(), 'verified_by' => DB::table('users')->value('id')]);
    hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/reject", $admin, ['note' => 'Withdrawn by the organization'])->assertOk();
    hmo_call('GET', $path, [])->assertJsonCount(0, 'data');
});

it('keeps a doctor\'s and a clinic\'s acceptance rights to their own doctor and location', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$otherClinic, , $otherManager] = clinic_with_manager('Cruz Medical Clinic');
    [$doctor, $doctorHeaders] = verified_doctor(status: 'ACTIVE');
    [, $stranger] = verified_doctor('7654321', 'ACTIVE');
    assign($clinic, $location, $manager, $doctorHeaders);
    [, $patient] = hmo_patient();
    $hmo = hmo_org();
    $path = "doctors/{$doctor->id}/accepted-hmos";
    $today = now('Asia/Manila')->toDateString();
    $inPerson = ['hmo_id' => $hmo, 'consultation_type' => 'IN_PERSON', 'clinic_location_id' => $location, 'effective_from' => $today];
    $online = ['hmo_id' => $hmo, 'consultation_type' => 'ONLINE', 'effective_from' => $today];

    foreach ([$stranger, $otherManager, $patient] as $who) {
        hmo_call('POST', $path, $who, $inPerson)->assertStatus(403);
        hmo_call('GET', "{$path}/records", $who)->assertStatus(403);
    }
    hmo_call('POST', $path, $manager, $online)->assertStatus(403);
    $id = hmo_call('POST', $path, $manager, $inPerson)->assertStatus(201)->assertJsonPath('data.verification_status', 'PENDING')->json('data.id');
    hmo_call('POST', $path, $doctorHeaders, $online)->assertStatus(201);
    hmo_call('GET', "{$path}/records", $manager)->assertOk()->assertJsonCount(1, 'data');
    hmo_call('GET', "{$path}/records", $doctorHeaders)->assertOk()->assertJsonCount(2, 'data');
    hmo_call('DELETE', "{$path}/{$id}", $otherManager)->assertStatus(403);
    hmo_call('DELETE', "{$path}/{$id}", $stranger)->assertStatus(403);
    hmo_call('DELETE', "{$path}/{$id}", $manager)->assertOk();
    hmo_call('POST', $path, $manager, $inPerson)->assertStatus(201);
});

it('needs a clean document and an unrelated reviewer to verify a clinic accreditation, and keeps the history', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$otherClinic, $otherLocation, $otherManager] = clinic_with_manager('Cruz Medical Clinic');
    [, $admin] = admin_session();
    [, $medical] = admin_session(Role::MedicalAdmin);
    $hmo = hmo_org();
    $base = "clinics/{$clinic}/locations/{$location}/hmo-accreditations";
    $body = ['hmo_id' => $hmo, 'accreditation_reference' => 'SYN-1', 'effective_from' => now('Asia/Manila')->toDateString()];
    $pdf = fn (string $content = '%PDF-1.4 synthetic letter') => ['document_type' => 'ACCREDITATION_LETTER', 'file' => UploadedFile::fake()->createWithContent('letter.pdf', $content)];

    [, $staff] = clinic_member($clinic, Role::ClinicStaff);
    hmo_call('POST', $base, $staff, $body)->assertStatus(403);
    hmo_call('POST', $base, $otherManager, $body)->assertStatus(403);
    hmo_call('POST', "clinics/{$clinic}/locations/{$otherLocation}/hmo-accreditations", $manager, $body)->assertStatus(404);
    $id = hmo_call('POST', $base, $manager, $body)->assertStatus(201)->assertJsonPath('data.verification_status', 'PENDING')->json('data.id');
    hmo_call('GET', "clinics/{$clinic}/accredited-hmos", [])->assertOk()->assertJsonCount(0, 'data');

    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $admin)->assertStatus(409)->assertJsonPath('reason_code', 'documents_required');
    app('auth')->forgetGuards();
    $this->withHeaders($otherManager)->post("/api/v1/clinics/{$otherClinic}/locations/{$otherLocation}/hmo-accreditations/{$id}/documents", $pdf(), ['Accept' => 'application/json'])->assertStatus(404);
    app('auth')->forgetGuards();
    $document = $this->withHeaders($manager)->post("/api/v1/{$base}/{$id}/documents", $pdf(), ['Accept' => 'application/json'])->assertStatus(201)->assertJsonPath('data.documents.0.scan_status', 'CLEAN')->json('data.documents.0.id');

    hmo_call('GET', "admin/hmo-reviews/accreditations/{$id}/documents/{$document}/file", $manager)->assertStatus(403);
    hmo_call('GET', "admin/hmo-reviews/accreditations/{$id}/documents/{$document}/file", $admin)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $manager)->assertStatus(403);
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $medical)->assertStatus(403);
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $admin)->assertOk()->assertJsonPath('data.documents.0.approved', true);
    hmo_call('GET', "clinics/{$clinic}/accredited-hmos", [])->assertJsonCount(1, 'data')->assertJsonPath('data.0.clinic_location_id', $location);
    hmo_call('GET', "clinics/{$otherClinic}/accredited-hmos", [])->assertJsonCount(0, 'data');

    hmo_call('DELETE', "{$base}/{$id}", $manager)->assertOk();
    hmo_call('GET', "clinics/{$clinic}/accredited-hmos", [])->assertJsonCount(0, 'data');
    expect(DB::table('hmo_accreditation_events')->orderBy('id')->pluck('to_status')->all())->toBe(['PENDING', 'VERIFIED', 'EXPIRED']);
});

it('quarantines an infected document and refuses to read or approve it', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [, $admin] = admin_session();
    $base = "clinics/{$clinic}/locations/{$location}/hmo-accreditations";
    $id = hmo_call('POST', $base, $manager, ['hmo_id' => hmo_org(), 'effective_from' => '2026-01-01'])->json('data.id');
    app('auth')->forgetGuards();
    $document = $this->withHeaders($manager)->post("/api/v1/{$base}/{$id}/documents", ['document_type' => 'OTHER', 'file' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4 '.FakeMalwareScanner::EICAR)], ['Accept' => 'application/json'])
        ->assertStatus(201)->assertJsonPath('data.documents.0.scan_status', 'QUARANTINED')->json('data.documents.0.id');

    hmo_call('GET', "admin/hmo-reviews/accreditations/{$id}/documents/{$document}/file", $admin)->assertStatus(409);
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $admin)->assertStatus(409);
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/verify", $admin, ['note' => Str::random(5)])->assertStatus(409);
});

function acceptance(string $hmo, array $extra = []): array
{
    return ['hmo_id' => $hmo, 'consultation_type' => 'ONLINE', 'effective_from' => now('Asia/Manila')->toDateString(), ...$extra];
}

it('takes acceptance only from a verified doctor, with one open row per organization, an open cap and a daily limit', function () {
    [$doctor, $headers] = verified_doctor(status: 'ACTIVE');
    $path = "doctors/{$doctor->id}/accepted-hmos";
    config(['hmo.limits.open_acceptances' => 2, 'hmo.limits.acceptances_per_day' => 3]);
    [$a, $b, $c, $d] = [hmo_org('Alon Sample Care'), hmo_org('Bituin Health Plans'), hmo_org('Kalinaw Sample Care'), hmo_org('Malaya Sample Health')];

    DB::table('doctor_profiles')->where('id', $doctor->id)->update(['onboarding_status' => 'REGISTERED']);
    hmo_call('POST', $path, $headers, acceptance($a))->assertStatus(409)->assertJsonPath('reason_code', 'doctor_not_verified');
    DB::table('doctor_profiles')->where('id', $doctor->id)->update(['onboarding_status' => 'ACTIVE']);

    $first = hmo_call('POST', $path, $headers, acceptance($a))->assertStatus(201)->json('data.id');
    hmo_call('POST', $path, $headers, acceptance($a, ['effective_from' => '2026-01-01']))->assertStatus(409)->assertJsonPath('reason_code', 'acceptance_exists');
    hmo_call('POST', $path, $headers, acceptance($b))->assertStatus(201);
    hmo_call('POST', $path, $headers, acceptance($c))->assertStatus(409)->assertJsonPath('reason_code', 'open_acceptance_limit');
    // Ending a row frees an open place but not the day's allowance.
    hmo_call('DELETE', "{$path}/{$first}", $headers)->assertOk();
    hmo_call('POST', $path, $headers, acceptance($c))->assertStatus(201);
    DB::table('hmo_doctor_acceptance')->where('hmo_id', $b)->update(['verification_status' => 'EXPIRED']);
    hmo_call('POST', $path, $headers, acceptance($d))->assertStatus(409)->assertJsonPath('code', 'DAILY_LIMIT_REACHED')->assertJsonPath('reason_code', 'daily_acceptance_limit');
});

it('lists the acceptance queue oldest first', function () {
    [$doctor, $headers] = verified_doctor(status: 'ACTIVE');
    [, $admin] = admin_session();
    $late = hmo_org('Alon Sample Care');
    $early = hmo_org('Malaya Sample Health');
    hmo_call('POST', "doctors/{$doctor->id}/accepted-hmos", $headers, acceptance($early))->assertStatus(201);
    $this->travel(1)->minutes();
    hmo_call('POST', "doctors/{$doctor->id}/accepted-hmos", $headers, acceptance($late))->assertStatus(201);

    hmo_call('GET', 'admin/hmo-reviews/acceptances', $admin)->assertOk()->assertJsonPath('data.0.hmo.id', $early)->assertJsonPath('data.1.hmo.id', $late);
});

it('refuses a reviewer who is a member of a clinic where the doctor practises, for online and in-person rows', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$doctor, $doctorHeaders] = verified_doctor(status: 'ACTIVE');
    assign($clinic, $location, $manager, $doctorHeaders);
    [$adminUser, $admin] = admin_session();
    [, $other] = admin_session();
    (new ClinicMember)->forceFill(['clinic_id' => $clinic, 'user_id' => $adminUser->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()])->save();
    $hmo = hmo_org();
    $path = "doctors/{$doctor->id}/accepted-hmos";

    foreach ([acceptance($hmo), acceptance($hmo, ['consultation_type' => 'IN_PERSON', 'clinic_location_id' => $location])] as $body) {
        $id = hmo_call('POST', $path, $doctorHeaders, $body)->assertStatus(201)->json('data.id');
        hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/verify", $admin)->assertStatus(403)->assertJsonPath('reason_code', 'conflict_of_interest');
        hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/verify", $other)->assertOk();
    }
});

it('hides public acceptance at a deactivated clinic, an inactive location or for a plan that is not in date', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$doctor, $doctorHeaders] = verified_doctor(status: 'ACTIVE');
    assign($clinic, $location, $manager, $doctorHeaders);
    [, $admin] = admin_session();
    [, $patient] = hmo_patient();
    $hmo = hmo_org();
    $plan = (string) Str::uuid7();
    DB::table('hmo_plans')->insert(['id' => $plan, 'hmo_id' => $hmo, 'plan_name' => 'Gold', 'verification_status' => 'VERIFIED', 'source_reference' => 'Synthetic']);
    $path = "doctors/{$doctor->id}/accepted-hmos";
    $id = hmo_call('POST', $path, $doctorHeaders, acceptance($hmo, ['consultation_type' => 'IN_PERSON', 'clinic_location_id' => $location, 'hmo_plan_id' => $plan]))->json('data.id');
    hmo_call('POST', "admin/hmo-reviews/acceptances/{$id}/verify", $admin)->assertOk();
    $shown = fn (int $count) => hmo_call('GET', $path, [])->assertOk()->assertJsonCount($count, 'data');
    $shown(1);

    DB::table('clinics')->where('id', $clinic)->update(['status' => 'INACTIVE']);
    $shown(0);
    DB::table('clinics')->where('id', $clinic)->update(['status' => 'ACTIVE']);
    DB::table('clinic_locations')->where('id', $location)->update(['status' => 'INACTIVE']);
    $shown(0);
    DB::table('clinic_locations')->where('id', $location)->update(['status' => 'ACTIVE']);

    foreach ([['effective_until' => '2020-01-01', 'effective_from' => null], ['effective_from' => '2099-01-01', 'effective_until' => null]] as $dates) {
        DB::table('hmo_plans')->where('id', $plan)->update($dates);
        $shown(0);
        hmo_call('GET', "hmos/{$hmo}/plans", $patient)->assertOk()->assertJsonCount(0, 'data');
    }
    DB::table('hmo_plans')->where('id', $plan)->update(['effective_from' => null]);
    $shown(1);
});

it('records the malware event even when the infected file cannot be deleted', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    $base = "clinics/{$clinic}/locations/{$location}/hmo-accreditations";
    $id = hmo_call('POST', $base, $manager, ['hmo_id' => hmo_org(), 'effective_from' => '2026-01-01'])->json('data.id');
    $disk = Mockery::mock(Storage::disk((string) config('mediconnect.credentials.disk')))->makePartial();
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('storage down'));
    Storage::set((string) config('mediconnect.credentials.disk'), $disk);
    app('auth')->forgetGuards();

    $this->withHeaders($manager)->post("/api/v1/{$base}/{$id}/documents", ['document_type' => 'OTHER', 'file' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4 '.FakeMalwareScanner::EICAR)], ['Accept' => 'application/json'])
        ->assertStatus(201)->assertJsonPath('data.documents.0.scan_status', 'QUARANTINED');
    expect(DB::table('security_events')->where('event_type', SecurityEventType::MalwareDetected->value)->count())->toBe(1);
});

it('rejects dates the database cannot hold', function () {
    [$doctor, $headers] = verified_doctor(status: 'ACTIVE');

    hmo_call('POST', "doctors/{$doctor->id}/accepted-hmos", $headers, acceptance(hmo_org(), ['effective_from' => '0000-01-01']))->assertStatus(422);
});

it('names the doctor, clinic and location to reviewers and tells the clinic why its accreditation was rejected', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$doctor, $doctorHeaders] = verified_doctor(status: 'ACTIVE');
    assign($clinic, $location, $manager, $doctorHeaders);
    [, $admin] = admin_session();
    $hmo = hmo_org();
    $clinicName = DB::table('clinics')->where('id', $clinic)->value('name');
    $locationName = DB::table('clinic_locations')->where('id', $location)->value('name');
    $base = "clinics/{$clinic}/locations/{$location}/hmo-accreditations";

    $path = "doctors/{$doctor->id}/accepted-hmos";
    hmo_call('POST', $path, $doctorHeaders, acceptance($hmo, ['consultation_type' => 'IN_PERSON', 'clinic_location_id' => $location]))->assertStatus(201);
    hmo_call('POST', $path, $doctorHeaders, acceptance($hmo))->assertStatus(201);
    $rows = collect(hmo_call('GET', 'admin/hmo-reviews/acceptances', $admin)->assertOk()->json('data'))->keyBy('consultation_type');
    expect($rows['IN_PERSON'])->toMatchArray(['doctor_name' => $doctor->display_name, 'clinic_name' => $clinicName, 'location_name' => $locationName])
        ->and($rows['ONLINE'])->toMatchArray(['doctor_name' => $doctor->display_name, 'clinic_name' => null, 'location_name' => null]);

    $id = hmo_call('POST', $base, $manager, ['hmo_id' => $hmo, 'effective_from' => '2026-01-01'])->assertStatus(201)->assertJsonPath('data.rejection_reason', null)->json('data.id');
    hmo_call('GET', 'admin/hmo-reviews/accreditations', $admin)->assertJsonPath('data.0.clinic_name', $clinicName)->assertJsonPath('data.0.location_name', $locationName);
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$id}/reject", $admin, ['note' => 'The letter has expired.'])->assertOk();
    hmo_call('GET', $base, $manager)->assertOk()->assertJsonPath('data.0.rejection_reason', 'The letter has expired.')->assertJsonMissingPath('data.0.history');

    [, , $otherManager] = clinic_with_manager('Cruz Medical Clinic');
    hmo_call('GET', $base, $otherManager)->assertStatus(403);
});

it('caps accreditation submissions per location: one waiting row per HMO, an open cap and a daily limit (m-3)', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    config(['hmo.limits.open_accreditations' => 2, 'hmo.limits.accreditations_per_day' => 3]);
    $submit = fn (string $hmo, string $from = '2026-01-01') => hmo_call('POST', "clinics/{$clinic}/locations/{$location}/hmo-accreditations", $manager, ['hmo_id' => $hmo, 'effective_from' => $from]);
    [$a, $b, $c] = [hmo_org(), hmo_org('Lakandula Care'), hmo_org('Tala Care')];

    $submit($a)->assertStatus(201);
    $submit($a, '2026-02-01')->assertStatus(409)->assertJsonPath('reason_code', 'accreditation_exists');
    $submit($b)->assertStatus(201);
    $submit($c)->assertStatus(409)->assertJsonPath('reason_code', 'open_accreditation_limit');
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'REJECTED']);
    $submit($c)->assertStatus(201);
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'REJECTED']);
    $submit($c, '2026-02-01')->assertStatus(409)->assertJsonPath('code', 'DAILY_LIMIT_REACHED')->assertJsonPath('reason_code', 'daily_accreditation_limit');
    DB::table('hmo_clinic_accreditations')->update(['created_at' => now()->subHours(25)]);
    $submit($c, '2026-02-01')->assertStatus(201);
});

it('lets no other clinic end an accreditation (T1)', function () {
    [$clinic, $location, $manager] = clinic_with_manager();
    [$otherClinic, $otherLocation, $otherManager] = clinic_with_manager('Cruz Medical Clinic');
    $hmo = hmo_org();
    $id = hmo_call('POST', "clinics/{$clinic}/locations/{$location}/hmo-accreditations", $manager, ['hmo_id' => $hmo, 'effective_from' => now('Asia/Manila')->toDateString()])->assertStatus(201)->json('data.id');
    // Published, so that an end would be seen by patients.
    DB::table('hmo_clinic_accreditations')->where('id', $id)->update(['verification_status' => 'VERIFIED']);
    $before = DB::table('hmo_clinic_accreditations')->where('id', $id)->first();
    $public = hmo_call('GET', "clinics/{$clinic}/accredited-hmos", [])->assertOk()->assertJsonCount(1, 'data')->json('data');

    hmo_call('DELETE', "clinics/{$clinic}/locations/{$location}/hmo-accreditations/{$id}", $otherManager)->assertStatus(403);
    hmo_call('DELETE', "clinics/{$otherClinic}/locations/{$otherLocation}/hmo-accreditations/{$id}", $otherManager)->assertStatus(404);

    expect(DB::table('hmo_clinic_accreditations')->where('id', $id)->first())->toEqual($before)
        ->and(hmo_call('GET', "clinics/{$clinic}/accredited-hmos", [])->json('data'))->toBe($public);
});
