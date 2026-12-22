<?php

use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Services\HmoTransaction;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* Directory, duplicate candidates and merge with redirects (§13.6, §13.7). */

beforeEach(fn () => $this->seed(RbacSeeder::class));

const MERGE_REASON = 'Same organization under an old brand';

it('queues look-alikes for review and never merges them; a dismissed pair stays dismissed', function () {
    [, $admin] = admin_session();
    hmo_org('Sinag Care Inc');
    hmo_call('POST', 'admin/hmos', $admin, ['canonical_name' => 'Sinag Care Corp'])->assertStatus(201)->assertJsonPath('data.verification_status', 'UNVERIFIED');

    $pair = hmo_call('GET', 'admin/hmos/duplicates', $admin)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.match_reason', 'match_key_equal')->json('data.0.id');
    hmo_call('POST', "admin/hmos/duplicates/{$pair}/classify", $admin, ['relationship_type' => 'NOT_DUPLICATE'])->assertOk();
    hmo_call('POST', "admin/hmos/duplicates/{$pair}/classify", $admin, ['relationship_type' => 'SAME_ORGANIZATION'])->assertStatus(409)->assertJsonPath('reason_code', 'duplicate_already_reviewed');
    $this->artisan('hmo:scan-duplicates')->assertSuccessful();

    expect(DB::table('hmo_duplicate_candidates')->pluck('review_status')->all())->toBe(['DISMISSED'])
        ->and(DB::table('hmos')->where('status', 'ACTIVE')->count())->toBe(2);
});

it('needs a source to verify and refuses a conflicting alias', function () {
    [, $admin] = admin_session();
    $a = hmo_org('Bituin Health Plans');
    $b = hmo_org('Lakandula Care');

    hmo_call('POST', 'admin/hmos', $admin, ['canonical_name' => 'Tala Health Plans', 'verify' => true])->assertStatus(422);
    hmo_call('POST', "admin/hmos/{$a}/aliases", $admin, ['alias_name' => 'BHP', 'alias_type' => 'ABBREVIATION'])->assertStatus(201);
    hmo_call('POST', "admin/hmos/{$b}/aliases", $admin, ['alias_name' => 'bhp', 'alias_type' => 'ABBREVIATION'])->assertStatus(409)->assertJsonPath('reason_code', 'alias_conflict');
    hmo_call('POST', "admin/hmos/{$b}/aliases", $admin, ['alias_name' => 'Bituin Health Plans', 'alias_type' => 'BRAND'])->assertStatus(409)->assertJsonPath('reason_code', 'alias_names_another_hmo');
});

it('merges: moves children, keeps history, redirects old ids through chains and keeps the old name findable', function () {
    [, $admin] = admin_session();
    [, $patient, $profile] = hmo_patient();
    $old = hmo_org('Kalinaw Sample Care');
    $mid = hmo_org('Malaya Sample Health');
    $new = hmo_org('Liwayway Sample Plans');
    $membership = hmo_membership($profile, $old);
    hmo_membership($profile, $old, hash: 'b');
    hmo_membership($profile, $mid, hash: 'b'); // the same card at the destination: that row stays on the source

    $moved = hmo_call('POST', "admin/hmos/{$old}/merge", $admin, ['destination_hmo_id' => $mid, 'reason' => MERGE_REASON])->assertOk()->json('data.moved_counts');
    hmo_call('POST', "admin/hmos/{$mid}/merge", $admin, ['destination_hmo_id' => $new, 'reason' => MERGE_REASON])->assertOk();

    expect($moved)->toMatchArray(['hmo_memberships' => 1, 'skipped_hmo_memberships' => 1])
        ->and(DB::table('hmo_memberships')->where('id', $membership)->value('hmo_id'))->toBe($new)
        ->and(DB::table('hmo_redirects')->where('old_hmo_id', $old)->value('new_hmo_id'))->toBe($new)
        ->and(DB::table('hmos')->where('id', $old)->value('status'))->toBe('MERGED')
        ->and(DB::table('hmo_merge_history')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'hmo.merged')->count())->toBe(2);
    hmo_call('GET', "hmos/{$old}", $patient)->assertOk()->assertJsonPath('data.id', $new)->assertJsonPath('data.redirected_from', $old);
    hmo_call('POST', 'hmos/match', $patient, ['input' => 'Kalinaw Sample Care'])->assertJsonPath('data.candidates.0.hmo_id', $new);
    hmo_call('POST', "admin/hmos/{$old}/merge", $admin, ['destination_hmo_id' => $new, 'reason' => MERGE_REASON])->assertStatus(409)->assertJsonPath('reason_code', 'source_already_merged');
    hmo_call('PATCH', "admin/hmos/{$old}", $admin, ['status' => 'ACTIVE'])->assertStatus(409)->assertJsonPath('reason_code', 'hmo_merged');
});

it('refuses a merge into itself, into an unverified row and between clashing plan codes', function () {
    [, $admin] = admin_session();
    $a = hmo_org('Kalinaw Sample Care');
    $b = hmo_org('Malaya Sample Health');
    $draft = hmo_org('Liwayway Sample Plans', ['verification_status' => 'UNVERIFIED']);
    $merge = fn (string $to) => hmo_call('POST', "admin/hmos/{$a}/merge", $admin, ['destination_hmo_id' => $to, 'reason' => MERGE_REASON]);

    $merge($a)->assertStatus(422);
    $merge($draft)->assertStatus(422);
    foreach ([$a, $b] as $hmo) {
        DB::table('hmo_plans')->insert(['id' => (string) Str::uuid7(), 'hmo_id' => $hmo, 'plan_code' => 'GOLD', 'plan_name' => 'Gold', 'source_reference' => 'Synthetic']);
    }
    $merge($b)->assertStatus(409)->assertJsonPath('reason_code', 'plan_code_conflict');
    expect(DB::table('hmo_merge_history')->count())->toBe(0);
});

it('needs hmos.merge and a fresh step-up to merge; a refusal is audited and nothing changes', function () {
    $a = hmo_org('Kalinaw Sample Care');
    $b = hmo_org('Malaya Sample Health');
    $body = ['destination_hmo_id' => $b, 'reason' => MERGE_REASON];
    [, $medical] = admin_session(Role::MedicalAdmin);
    [, $patient] = hmo_patient();
    [, $weak] = admin_session(stepUp: false);

    hmo_call('POST', "admin/hmos/{$a}/merge", $medical, $body)->assertForbidden();
    hmo_call('POST', "admin/hmos/{$a}/merge", $patient, $body)->assertForbidden();
    hmo_call('POST', "admin/hmos/{$a}/merge", $weak, $body)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
    hmo_call('POST', "admin/hmos/{$a}/merge", [], $body)->assertStatus(401);

    expect(DB::table('hmos')->where('status', 'MERGED')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'hmo.permission_denied')->count())->toBe(2);
});

it('never puts a membership number or member name in audit rows or responses', function () {
    [, $admin] = admin_session();
    [, , $profile] = hmo_patient();
    $a = hmo_org('Kalinaw Sample Care');
    $b = hmo_org('Malaya Sample Health');
    hmo_membership($profile, $a);

    $response = hmo_call('POST', "admin/hmos/{$a}/merge", $admin, ['destination_hmo_id' => $b, 'reason' => MERGE_REASON])->assertOk();
    $everything = $response->getContent().json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('hmo_merge_history')->get());

    expect($everything)->not->toContain('cipher')->not->toContain(str_repeat('a', 64));
});

it('does not turn the merged name into an alias when another organization has that name (M-2)', function () {
    [, $admin] = admin_session();
    $source = hmo_org('Kalinaw Sample Care');
    $destination = hmo_org('Malaya Sample Health');
    hmo_org('Kalinaw Sample Care', ['slug' => 'kalinaw-other', 'verification_status' => 'UNVERIFIED']);

    hmo_call('POST', "admin/hmos/{$source}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => MERGE_REASON])
        ->assertOk()->assertJsonPath('data.moved_counts.skipped_source_name_alias', 1);
    expect(DB::table('hmo_aliases')->count())->toBe(0);
});

it('reports a merge as done when the duplicate scan after it fails (L-3)', function () {
    [, $admin] = admin_session();
    $source = hmo_org('Kalinaw Sample Care');
    $destination = hmo_org('Malaya Sample Health');
    $failed = false;
    DB::listen(function ($query) use (&$failed) {
        if (str_contains($query->sql, 'similarity(o.normalized_name')) {
            $failed = true;
            throw new RuntimeException('scan failed');
        }
    });

    hmo_call('POST', "admin/hmos/{$source}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => MERGE_REASON])->assertOk();
    expect($failed)->toBeTrue()->and(DB::table('hmos')->where('id', $source)->value('status'))->toBe('MERGED');
});

it('maps a deadlock inside a nested transaction to 409 busy (L-2)', function () {
    expect(fn () => DB::transaction(fn () => HmoTransaction::run(fn () => throw new DeadlockException('deadlock detected'))))
        ->toThrow(HmoRefused::class, 'in progress');
});

it('falls back to the canonical name when the legal name is cleared, and refuses a source date before 1900 (m-1, m-2)', function () {
    [, $admin] = admin_session();
    $id = hmo_org('Kalinaw Sample Care', legal: 'Kalinaw Sample Care Incorporated');

    hmo_call('PATCH', "admin/hmos/{$id}", $admin, ['legal_name' => null])->assertOk()->assertJsonPath('data.legal_name', 'Kalinaw Sample Care');
    hmo_call('PATCH', "admin/hmos/{$id}", $admin, ['legal_name' => '', 'canonical_name' => 'Tala Sample Care'])->assertOk()->assertJsonPath('data.legal_name', 'Tala Sample Care');
    hmo_call('PATCH', "admin/hmos/{$id}", $admin, ['source_date' => '0000-01-01'])->assertStatus(422);
    hmo_call('POST', 'admin/hmos', $admin, ['canonical_name' => 'Malaya Sample Health', 'source_date' => '0000-01-01'])->assertStatus(422);
});
