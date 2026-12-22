<?php

use App\Modules\Patients\Contracts\PatientProfiles;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* Patient HMO memberships (§12.7): encrypted, masked, own or authorized dependent only, retired never deleted. Synthetic numbers. */

beforeEach(fn () => $this->seed(RbacSeeder::class));

const CARD = 'ZX-0000 9911';

function card_body(string $profile, array $extra = []): array
{
    return ['patient_profile_id' => $profile, 'membership_number' => CARD, 'member_name' => 'Ana Santos', ...$extra];
}

it('saves a card encrypted, returns it masked, refuses a duplicate and keeps the number out of audit', function () {
    [, $patient, $profile] = hmo_patient();
    $hmo = hmo_org();

    $res = hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, ['hmo_id' => $hmo]))->assertStatus(201)
        ->assertJsonPath('data.membership_number_masked', '••••9911')->assertJsonPath('data.hmo.id', $hmo)->assertJsonPath('data.verification_status', 'UNVERIFIED')
        ->assertJsonPath('data.coverage_requires_manual_confirmation', true);
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, ['hmo_id' => $hmo, 'membership_number' => 'zx00009911']))->assertStatus(409)->assertJsonPath('reason_code', 'membership_exists');

    $row = DB::table('hmo_memberships')->first();
    $stored = json_encode([$row, DB::table('audit_logs')->get()]);
    expect($res->getContent())->not->toContain('00009911')
        ->and($stored)->not->toContain('00009911')->not->toContain('Ana Santos')
        ->and(Crypt::decryptString($row->membership_number_encrypted))->toBe('ZX00009911');
    hmo_call('GET', 'patients/me/hmo-memberships', $patient)->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.membership_number');
});

it('applies one number rule without echoing the value', function (string $number) {
    [, $patient, $profile] = hmo_patient();

    $res = hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, ['hmo_id' => hmo_org(), 'membership_number' => $number]))->assertStatus(422);
    expect($res->json('errors'))->toHaveKey('membership_number')->and($res->getContent())->not->toContain($number);
})->with(['AB1', 'ZX99#7766', str_repeat('Z9', 21)]);

it('refuses merged, unverified and unknown organizations, and plans that are not verified plans of it', function () {
    [, $patient, $profile] = hmo_patient();
    [, $admin] = admin_session();
    $old = hmo_org('Kalinaw Sample Care');
    $new = hmo_org('Malaya Sample Health');
    hmo_call('POST', "admin/hmos/{$old}/merge", $admin, ['destination_hmo_id' => $new, 'reason' => 'Same organization'])->assertOk();
    $save = fn (array $extra) => hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, $extra));

    $save(['hmo_id' => $old])->assertStatus(409)->assertJsonPath('reason_code', 'hmo_merged');
    $save(['hmo_id' => hmo_org('Draft Sample Care', ['verification_status' => 'UNVERIFIED'])])->assertStatus(422);
    $save(['hmo_id' => (string) Str::uuid7()])->assertStatus(404);
    $plan = (string) Str::uuid7();
    DB::table('hmo_plans')->insert(['id' => $plan, 'hmo_id' => $new, 'plan_name' => 'Gold', 'verification_status' => 'UNVERIFIED']);
    $save(['hmo_id' => $new, 'hmo_plan_id' => $plan])->assertStatus(422);
    DB::table('hmo_plans')->where('id', $plan)->update(['verification_status' => 'VERIFIED']);
    $save(['hmo_id' => $new, 'hmo_plan_id' => $plan])->assertStatus(201)->assertJsonPath('data.plan.name', 'Gold');
    expect(DB::table('hmo_memberships')->count())->toBe(1);
});

it('gives no access to another patient: list, create, edit, remove, principal and submission are all refused', function () {
    [, $owner, $ownerProfile] = hmo_patient();
    [, $other, $otherProfile] = hmo_patient();
    $hmo = hmo_org();
    $id = hmo_call('POST', 'patients/me/hmo-memberships', $owner, card_body($ownerProfile, ['hmo_id' => $hmo]))->json('data.id');
    $submission = hmo_call('POST', 'hmos/submissions', $owner, ['input' => 'Unlisted Sample Care'])->json('data.submission.id');

    hmo_call('GET', 'patients/me/hmo-memberships', $other)->assertOk()->assertJsonCount(0, 'data');
    hmo_call('GET', "patients/me/hmo-memberships?patient_profile_id={$ownerProfile}", $other)->assertStatus(404);
    hmo_call('POST', 'patients/me/hmo-memberships', $other, card_body($ownerProfile, ['hmo_id' => $hmo]))->assertStatus(404);
    hmo_call('PATCH', "patients/me/hmo-memberships/{$id}", $other, ['member_name' => 'Changed Name'])->assertStatus(404);
    hmo_call('DELETE', "patients/me/hmo-memberships/{$id}", $other)->assertStatus(404);
    hmo_call('POST', 'patients/me/hmo-memberships', $other, card_body($otherProfile, ['hmo_id' => $hmo, 'principal_member_id' => $id, 'relationship_to_principal' => 'CHILD']))->assertStatus(422);
    hmo_call('POST', 'patients/me/hmo-memberships', $other, card_body($otherProfile, ['hmo_submission_id' => $submission]))->assertStatus(422);
    expect(DB::table('hmo_memberships')->count())->toBe(1)->and(DB::table('hmo_memberships')->whereNull('retired_at')->count())->toBe(1);
});

it('serves a guardian for an authorized dependent, and no longer once the link is revoked', function () {
    [, $guardian] = hmo_patient();
    $child = hmo_call('POST', 'patients/me/dependents', $guardian, ['first_name' => 'Ben', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD', 'guardian_attestation' => true, 'guardian_attestation_version' => (string) config('mediconnect.dependents.guardian_attestation_version')])->assertStatus(201)->json('data.id');
    $id = hmo_call('POST', 'patients/me/hmo-memberships', $guardian, card_body($child, ['hmo_id' => hmo_org()]))->assertStatus(201)->json('data.id');

    hmo_call('DELETE', "patients/me/dependents/{$child}", $guardian)->assertOk();
    hmo_call('GET', 'patients/me/hmo-memberships', $guardian)->assertOk()->assertJsonCount(0, 'data');
    hmo_call('PATCH', "patients/me/hmo-memberships/{$id}", $guardian, ['member_name' => 'Changed Name'])->assertStatus(404);
});

it('keeps a card under a pending submission, moves it on approval, and refuses a decided submission', function () {
    [, $patient, $profile] = hmo_patient();
    [, $admin] = admin_session();
    $submission = hmo_call('POST', 'hmos/submissions', $patient, ['input' => 'Unlisted Sample Care'])->json('data.submission.id');
    $body = card_body($profile, ['hmo_submission_id' => $submission]);
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, $body)->assertStatus(201)->assertJsonPath('data.hmo', null)->assertJsonPath('data.submission.pending_review', true);
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, $body)->assertStatus(409)->assertJsonPath('reason_code', 'membership_exists');

    $hmo = hmo_org('Listed Sample Care');
    hmo_call('POST', "admin/hmos/submissions/{$submission}/resolve", $admin, ['hmo_id' => $hmo])->assertOk();
    hmo_call('GET', 'patients/me/hmo-memberships', $patient)->assertJsonPath('data.0.hmo.id', $hmo);
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, [...$body, 'membership_number' => 'ZX00002222'])->assertStatus(409)->assertJsonPath('reason_code', 'submission_already_decided');
});

it('retires a card instead of deleting it, and lets the same card be added again', function () {
    [, $patient, $profile] = hmo_patient();
    $body = card_body($profile, ['hmo_id' => hmo_org()]);
    $id = hmo_call('POST', 'patients/me/hmo-memberships', $patient, $body)->json('data.id');
    DB::table('hmo_memberships')->where('id', $id)->update(['verification_status' => 'VERIFIED', 'verified_at' => now()]);

    hmo_call('PATCH', "patients/me/hmo-memberships/{$id}", $patient, ['member_name' => 'Ana R Santos'])->assertOk()->assertJsonPath('data.verification_status', 'UNVERIFIED');
    hmo_call('PATCH', "patients/me/hmo-memberships/{$id}", $patient, ['hmo_id' => hmo_org('Other Sample Care')])->assertStatus(422);
    hmo_call('DELETE', "patients/me/hmo-memberships/{$id}", $patient)->assertOk();
    hmo_call('DELETE', "patients/me/hmo-memberships/{$id}", $patient)->assertStatus(404);
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, $body)->assertStatus(201);

    expect(DB::table('hmo_memberships')->count())->toBe(2)->and(DB::table('hmo_memberships')->whereNotNull('retired_at')->count())->toBe(1);
});

it('erases number and name when the account is anonymised', function () {
    [$user, $patient, $profile] = hmo_patient();
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, ['hmo_id' => hmo_org()]))->assertStatus(201);

    app(PatientProfiles::class)->anonymizeForAccount($user);

    $row = DB::table('hmo_memberships')->first();
    expect($row->retired_at)->not->toBeNull()->and($row->membership_number_last4)->toBeNull()
        ->and(Crypt::decryptString($row->membership_number_encrypted))->toBe('ERASED')
        ->and(Crypt::decryptString($row->member_name_encrypted))->toBe('Deleted Patient');
});

it('refuses a role without hmos.submit and audits it', function () {
    [, $finance] = admin_session(Role::FinanceOfficer, stepUp: false);

    hmo_call('GET', 'patients/me/hmo-memberships', $finance)->assertStatus(403);
    expect(DB::table('audit_logs')->where('action', 'hmo.permission_denied')->count())->toBe(1);
});

it('erases the card of a dependent who was removed before the guardian deleted the account, but not one another guardian holds', function () {
    [$user, $guardian, $profile] = hmo_patient();
    [, , $otherProfile] = hmo_patient();
    $hmo = hmo_org();
    $attest = ['guardian_attestation' => true, 'guardian_attestation_version' => (string) config('mediconnect.dependents.guardian_attestation_version')];
    $children = [];
    foreach (['Ben', 'Cara'] as $name) {
        $child = hmo_call('POST', 'patients/me/dependents', $guardian, ['first_name' => $name, 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD', ...$attest])->assertStatus(201)->json('data.id');
        hmo_call('POST', 'patients/me/hmo-memberships', $guardian, card_body($child, ['hmo_id' => $hmo]))->assertStatus(201);
        $children[$name] = $child;
    }
    DB::table('dependents')->insert([...(array) DB::table('dependents')->where('dependent_patient_profile_id', $children['Cara'])->first(), 'id' => (string) Str::uuid7(), 'guardian_patient_profile_id' => $otherProfile]);
    foreach ($children as $child) {
        DB::table('dependents')->where('guardian_patient_profile_id', $profile)->where('dependent_patient_profile_id', $child)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);
    }

    app(PatientProfiles::class)->anonymizeForAccount($user);

    $card = fn (string $child) => DB::table('hmo_memberships')->where('patient_profile_id', $child)->first();
    expect(Crypt::decryptString($card($children['Ben'])->membership_number_encrypted))->toBe('ERASED')
        ->and(Crypt::decryptString($card($children['Ben'])->member_name_encrypted))->toBe('Deleted Patient')
        ->and($card($children['Ben'])->membership_number_last4)->toBeNull()
        ->and(Crypt::decryptString($card($children['Cara'])->membership_number_encrypted))->toBe('ZX00009911');
});

it('shows the real status of the submission a card sits under', function () {
    [, $patient, $profile] = hmo_patient();
    [, $admin] = admin_session();
    $submission = hmo_call('POST', 'hmos/submissions', $patient, ['input' => 'Unlisted Sample Care'])->json('data.submission.id');
    hmo_call('POST', 'patients/me/hmo-memberships', $patient, card_body($profile, ['hmo_submission_id' => $submission]))->assertStatus(201);
    hmo_call('POST', "admin/hmos/submissions/{$submission}/reject", $admin, ['note' => 'Not an organization'])->assertOk();

    hmo_call('GET', 'patients/me/hmo-memberships', $patient)->assertOk()->assertJsonPath('data.0.submission.status', 'REJECTED')->assertJsonPath('data.0.submission.pending_review', false);
});
