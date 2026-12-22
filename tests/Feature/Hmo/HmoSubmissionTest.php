<?php

use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;

/* Patient submissions and their review (§13.5): collapse, ownership, never auto-approved, decisions audited. */

beforeEach(fn () => $this->seed(RbacSeeder::class));

it('returns an exact match without storing a submission', function () {
    $id = hmo_org('Bituin Health Plans');
    [, $headers] = hmo_patient();

    hmo_call('POST', 'hmos/submissions', $headers, ['input' => 'BITUIN HEALTHPLANS'])->assertOk()->assertJsonPath('data.outcome', 'MATCHED')->assertJsonPath('data.hmo.id', $id);
    expect(DB::table('hmo_submissions')->count())->toBe(0);
});

it('collapses the same name onto one pending submission and shows each patient only their own text', function () {
    [, $one] = hmo_patient();
    [, $two] = hmo_patient();

    $first = hmo_call('POST', 'hmos/submissions', $one, ['input' => 'Mabuhay Sample Care Inc.'])->assertStatus(201)->assertJsonPath('data.submission.status', 'PENDING_REVIEW');
    $second = hmo_call('POST', 'hmos/submissions', $two, ['input' => 'mabuhay sample care'])->assertOk()->assertJsonPath('data.created', false);
    hmo_call('POST', 'hmos/submissions', $two, ['input' => 'Mabuhay SampleCare'])->assertOk();

    expect($second->json('data.submission.id'))->toBe($first->json('data.submission.id'))
        ->and(DB::table('hmo_submissions')->count())->toBe(1)
        ->and((int) DB::table('hmo_submissions')->value('submitter_count'))->toBe(2)
        ->and(DB::table('hmos')->count())->toBe(0);
    hmo_call('GET', 'hmos/submissions', $two)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'mabuhay sample care')->assertDontSee('Sample Care Inc.');
    [, $three] = hmo_patient();
    hmo_call('GET', 'hmos/submissions', $three)->assertOk()->assertJsonCount(0, 'data');
});

it('approves a submission into a verified organization and moves the memberships saved under it, once', function () {
    [, $patient, $profile] = hmo_patient();
    $submission = hmo_call('POST', 'hmos/submissions', $patient, ['input' => 'Mabuhay Sample Care'])->json('data.submission.id');
    $membership = hmo_membership($profile, null, $submission);
    hmo_membership($profile, null, $submission); // the same card saved twice: one moves, the copy stays
    [, $admin] = admin_session();
    $body = ['canonical_name' => 'Mabuhay Sample Care', 'source_reference' => 'Synthetic test register'];

    hmo_call('GET', 'admin/hmos/submissions', $admin)->assertOk()->assertJsonPath('data.0.submitter_count', 1);
    $hmo = hmo_call('POST', "admin/hmos/submissions/{$submission}/approve", $admin, $body)->assertOk()
        ->assertJsonPath('data.hmo.verification_status', 'VERIFIED')->assertJsonPath('data.memberships_moved', 1)->assertJsonPath('data.memberships_skipped', 1)->json('data.hmo.id');
    hmo_call('POST', "admin/hmos/submissions/{$submission}/reject", $admin, ['note' => 'Too late'])->assertStatus(409)->assertJsonPath('reason_code', 'submission_already_decided');

    expect(DB::table('hmo_memberships')->where('hmo_id', $hmo)->count())->toBe(1)
        ->and(DB::table('hmo_memberships')->where('id', $membership)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'hmo.submission_approved')->count())->toBe(1);
});

it('resolves, rejects and asks for information, and a submission asked for information still collapses', function () {
    $hmo = hmo_org('Bituin Health Plans');
    [, $patient] = hmo_patient();
    [, $other] = hmo_patient();
    [, $admin] = admin_session();
    $submit = fn (string $name, array $who) => hmo_call('POST', 'hmos/submissions', $who, ['input' => $name])->json('data.submission.id');
    $a = $submit('BHP Card', $patient);
    $b = $submit('Unknown Sample Plan', $patient);

    hmo_call('POST', "admin/hmos/submissions/{$a}/resolve", $admin, ['hmo_id' => $hmo])->assertOk()->assertJsonPath('data.hmo.id', $hmo);
    hmo_call('POST', "admin/hmos/submissions/{$b}/request-info", $admin, ['note' => 'Which card?'])->assertOk();
    expect($submit('Unknown Sample Plan', $other))->toBe($b);
    hmo_call('POST', "admin/hmos/submissions/{$b}/reject", $admin, ['note' => 'Not an HMO'])->assertOk();
    hmo_call('GET', 'hmos/submissions', $patient)->assertOk()->assertDontSee('Not an HMO');
    expect(DB::table('hmo_submissions')->where('id', $b)->value('status'))->toBe('REJECTED');
});

it('refuses review without hmos.verify, and audits the refusal', function () {
    [, $patient] = hmo_patient();
    $id = hmo_call('POST', 'hmos/submissions', $patient, ['input' => 'Unknown Sample Plan'])->json('data.submission.id');
    [, $medical] = admin_session(Role::MedicalAdmin);

    foreach ([$patient, $medical] as $headers) {
        hmo_call('GET', 'admin/hmos/submissions', $headers)->assertForbidden();
        hmo_call('POST', "admin/hmos/submissions/{$id}/approve", $headers, ['canonical_name' => 'Unknown Sample Plan', 'source_reference' => 'none'])->assertForbidden();
    }
    expect(DB::table('hmos')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'hmo.permission_denied')->count())->toBe(4);
});
