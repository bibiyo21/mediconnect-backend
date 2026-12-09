<?php

use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Models\RoleGrantRequest;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Rbac\Services\RoleGrantNotices;
use App\Modules\Rbac\Services\RoleGrantRequests;
use App\Modules\Users\Models\User;
use App\Shared\Database\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/*
 * HAG-87 (sec-p6 M-1): FINANCE_OFFICER is granted only when a second SUPER_ADMIN approves a request within 72 hours. Nobody holds the role
 * before that, the requester and the grantee can never approve, every step needs a step-up and a key, and every step is audited.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
});

/** A call to the role-grant API with a fresh Idempotency-Key unless one is given. */
function rg(string $method, string $path, array $headers, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/admin/role-grant-requests'.$path, $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function rg_read(string $path, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/admin/role-grant-requests'.$path, $headers);
}

/** Asks for FINANCE_OFFICER for $target as the session in $headers. Returns the request id. */
function rg_ask(array $headers, User $target, string $reason = 'Joins the finance team on Monday'): string
{
    return (string) rg('POST', '', $headers, ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => $reason])->assertCreated()->json('data.id');
}

function rg_row(string $id): stdClass
{
    return DB::table('role_grant_requests')->where('id', $id)->first();
}

function rg_holds(User $user, string $role = 'FINANCE_OFFICER'): bool
{
    return User::query()->findOrFail($user->id)->hasRole($role);
}

/** @return list<string> */
function rg_audit_actions(): array
{
    return DB::table('audit_logs')->where('action', 'like', 'rbac.role_grant_%')->orderBy('id')->pluck('action')->all();
}

/** A fresh step-up for a session that has outlived its last one (the clock moves 31 s, as the TOTP code of the same step cannot be used twice). */
function rg_step_up(string $secret, array $headers): void
{
    test()->travel(31)->seconds();
    app('auth')->forgetGuards();
    test()->postJson('/api/v1/auth/mfa/step-up', ['code' => current_totp($secret)], $headers)->assertOk();
    app('auth')->forgetGuards();
}

/** Two SUPER_ADMIN sessions, A (asks) and B (approves), and an ordinary account to be given the role. @return array{0: User, 1: array, 2: User, 3: array, 4: User} */
function rg_pair(): array
{
    [$a, $ah] = admin_session(Role::SuperAdmin);
    [$b, $bh] = admin_session(Role::SuperAdmin);

    return [$a, $ah, $b, $bh, account(Role::SupportAgent)];
}

it('creates a pending request that grants nothing, expires in 72 hours, and tells the other SUPER_ADMINs generically', function () {
    [$a, $ah, $b, , $target] = rg_pair();
    $third = account(Role::SuperAdmin); // every other active SUPER_ADMIN is told
    $suspended = account(Role::SuperAdmin);
    $suspended->forceFill(['status' => 'SUSPENDED'])->save();

    $response = rg('POST', '', $ah, ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Joins the finance team on Monday'])->assertCreated()
        ->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.role', 'FINANCE_OFFICER')->assertJsonPath('data.target.id', $target->id)
        ->assertJsonPath('data.requested_by.id', $a->id)->assertJsonPath('data.can_approve', false)->assertJsonPath('data.can_cancel', true)
        ->assertJsonPath('data.expires_at', now()->addHours(72)->toIso8601ZuluString());
    $id = $response->json('data.id');

    expect(rg_holds($target))->toBeFalse()->and(User::find($target->id)->can('payouts.process'))->toBeFalse();
    expect(rg_audit_actions())->toBe(['rbac.role_grant_requested'])
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_requested')->value('actor_user_id'))->toBe($a->id);

    $notified = DB::table('notifications')->where('type', 'rbac.role_grant_requested')->get();
    $data = fn (stdClass $row): array => json_decode($row->data, true);
    expect($notified->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$b->id, $third->id])->sort()->values()->all())
        ->and($data($notified->first()))->toMatchArray(['title' => RoleGrantNotices::REQUESTED_TITLE, 'body' => RoleGrantNotices::REQUESTED_BODY, 'push_title' => RoleGrantNotices::REQUESTED_TITLE, 'push_body' => RoleGrantNotices::REQUESTED_BODY, 'role_grant_request_id' => $id]);
    // Nothing identifying in the text or the data: no role, no email, no reason.
    foreach ($notified as $row) {
        expect(json_encode($row))->not->toContain('FINANCE')->not->toContain($target->email)->not->toContain($a->email)->not->toContain('finance team');
    }
    expect(DB::table('notifications')->whereIn('notifiable_id', [$a->id, $target->id, $suspended->id])->where('type', 'rbac.role_grant_requested')->count())->toBe(0);
    expect(rg_row($id)->status)->toBe('PENDING');
});

it('does not let the requester approve their own request, and nothing changes', function () {
    [, $ah, , , $target] = rg_pair();
    $id = rg_ask($ah, $target);

    rg('POST', "/{$id}/approve", $ah)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN')->assertJsonPath('reason_code', 'self_approval');

    expect(rg_holds($target))->toBeFalse()->and(rg_row($id)->status)->toBe('PENDING')->and(rg_audit_actions())->toBe(['rbac.role_grant_requested']);
});

it('lets a different SUPER_ADMIN approve: the role is granted in that step, audited, and the grantee is told generically', function () {
    [$a, $ah, $b, $bh, $target] = rg_pair();
    $id = rg_ask($ah, $target);
    expect(rg_holds($target))->toBeFalse();

    rg('POST', "/{$id}/approve", $bh, ['reason' => 'Checked with HR'])->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.decided_by', $b->id)
        ->assertJsonPath('data.can_approve', false);

    $row = rg_row($id);
    expect(rg_holds($target))->toBeTrue()->and(User::find($target->id)->can('payouts.process'))->toBeTrue()
        ->and($row->status)->toBe('APPROVED')->and($row->decided_by)->toBe($b->id)->and($row->requested_by)->toBe($a->id)->and($row->decision_reason)->toBe('Checked with HR')
        ->and(rg_audit_actions())->toBe(['rbac.role_grant_requested', 'rbac.role_grant_approved'])
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_approved')->value('actor_user_id'))->toBe($b->id)
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_assigned')->where('subject_id', $target->id)->value('actor_user_id'))->toBe($b->id);

    $notice = DB::table('notifications')->where('type', 'rbac.role_grant_approved')->sole();
    expect($notice->notifiable_id)->toBe($target->id)->and(json_decode($notice->data, true))->toMatchArray(['title' => RoleGrantNotices::APPROVED_TITLE, 'body' => RoleGrantNotices::APPROVED_BODY])
        ->and(json_encode($notice))->not->toContain('FINANCE');
    // M-1: every active SUPER_ADMIN (the requester and the approver too) learns of the approval, generically.
    $admins = DB::table('notifications')->where('type', 'rbac.role_grant_approved_admin')->get();
    expect($admins->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all())
        ->and(json_decode($admins->first()->data, true))->toMatchArray(['title' => RoleGrantNotices::ADMIN_APPROVED_TITLE, 'body' => RoleGrantNotices::ADMIN_APPROVED_BODY, 'role_grant_request_id' => $id])
        ->and(json_encode($admins))->not->toContain('FINANCE')->not->toContain($target->email)->not->toContain('HR');

    // Decided once: nobody approves, rejects or cancels it again.
    rg('POST', "/{$id}/approve", $bh)->assertStatus(409)->assertJsonPath('reason_code', 'request_already_decided')->assertJsonPath('errors.current_status.0', 'APPROVED');
    rg('POST', "/{$id}/reject", $bh, ['reason' => 'Changed my mind'])->assertStatus(409);
    rg('POST', "/{$id}/cancel", $ah, ['reason' => 'Changed my mind'])->assertStatus(409);
});

it('does not let the subject of a request approve it, even as a SUPER_ADMIN', function () {
    [, $ah, $b, $bh] = rg_pair();
    account(Role::SuperAdmin); // a third, so removing $b would still leave two
    $id = (string) rg('POST', '', $ah, ['user_id' => $b->id, 'role' => 'SUPER_ADMIN', 'action' => 'REVOKE', 'reason' => 'Leaves the company'])->assertCreated()->json('data.id');

    rg('POST', "/{$id}/approve", $bh)->assertForbidden()->assertJsonPath('reason_code', 'own_grant');

    expect(rg_holds($b, 'SUPER_ADMIN'))->toBeTrue()->and(rg_row($id)->status)->toBe('PENDING');
});

it('gives nothing through the roles endpoint: FINANCE_OFFICER cannot be granted in one step by anyone', function () {
    [, $ah, , , $target] = rg_pair();
    app('auth')->forgetGuards();

    $this->putJson("/api/v1/admin/users/{$target->id}/roles", ['roles' => ['SUPPORT_AGENT', 'FINANCE_OFFICER'], 'reason' => 'Needs payouts access'], $ah)
        ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrorFor('roles');

    expect(rg_holds($target))->toBeFalse()->and(rg_holds($target, 'SUPPORT_AGENT'))->toBeTrue();
    // Other roles still change in one step, and a held FINANCE_OFFICER may stay while another role is added.
    $this->putJson("/api/v1/admin/users/{$target->id}/roles", ['roles' => ['SUPPORT_AGENT', 'MODERATOR'], 'reason' => 'Also moderates'], $ah)->assertOk();
});

it('keeps revoking FINANCE_OFFICER a single step', function () {
    [, $ah] = rg_pair();
    $finance = account(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    $this->putJson("/api/v1/admin/users/{$finance->id}/roles", ['roles' => [], 'reason' => 'Left the finance team'], $ah)->assertOk();

    expect(rg_holds($finance))->toBeFalse()->and(DB::table('audit_logs')->where('action', 'rbac.role_revoked')->where('subject_id', $finance->id)->exists())->toBeTrue()
        ->and(DB::table('role_grant_requests')->count())->toBe(0);
});

it('refuses everyone but an active SUPER_ADMIN, even with roles.manage', function () {
    [, $ah, , , $target] = rg_pair();
    $id = rg_ask($ah, $target);
    $roles = [Role::Admin, Role::MedicalAdmin, Role::FinanceOfficer, Role::SupportAgent, Role::ClinicManager, Role::Moderator];

    foreach ($roles as $role) {
        [$who, $headers] = admin_session($role);
        $who->givePermissionTo('roles.manage'); // the permission alone is not enough: the role is checked too
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach ([['GET', ''], ['GET', "/{$id}"], ['POST', ''], ['POST', "/{$id}/approve"], ['POST', "/{$id}/reject"], ['POST', "/{$id}/cancel"]] as [$method, $path]) {
            rg($method, $path, $headers, $method === 'POST' ? ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Because I say so'] : [])
                ->assertForbidden();
        }
    }
    // A patient (not even privileged) and a signed-out caller.
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/role-grant-requests', signed_in(patient_account()))->assertForbidden();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/role-grant-requests')->assertUnauthorized();

    expect(rg_row($id)->status)->toBe('PENDING')->and(DB::table('role_grant_requests')->count())->toBe(1);
});

it('needs a fresh step-up and an Idempotency-Key on every change', function () {
    [, $ah, , , $target] = rg_pair();
    $id = rg_ask($ah, $target);
    [, $noStepUp] = admin_session(Role::SuperAdmin, stepUp: false);

    foreach ([['POST', '', ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Joins finance']], ['POST', "/{$id}/approve", []], ['POST', "/{$id}/reject", ['reason' => 'No longer needed']]] as [$method, $path, $body]) {
        rg($method, $path, $noStepUp, $body)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
    }
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/role-grant-requests/{$id}/approve", [], $noStepUp)->assertStatus(401); // step-up is judged first
    [, $bh] = admin_session(Role::SuperAdmin);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/role-grant-requests/{$id}/approve", [], $bh)->assertStatus(400); // a fresh step-up, but no key

    expect(rg_holds($target))->toBeFalse()->and(rg_row($id)->status)->toBe('PENDING');
});

it('replays an approval with the same key once, and refuses the key for a different request', function () {
    [, $ah, , $bh, $target] = rg_pair();
    $id = rg_ask($ah, $target);
    $other = account(Role::Moderator);
    $otherId = rg_ask($ah, $other);
    $key = (string) Str::uuid7();

    rg('POST', "/{$id}/approve", $bh, ['reason' => 'Checked with HR'], $key)->assertOk();
    rg('POST', "/{$id}/approve", $bh, ['reason' => 'Checked with HR'], $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    rg('POST', "/{$id}/approve", $bh, ['reason' => 'A different note'], $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(DB::table('audit_logs')->where('action', 'rbac.role_grant_approved')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'rbac.role_grant_approved')->count())->toBe(1)
        ->and(rg_holds($target))->toBeTrue()->and(rg_holds($other))->toBeFalse()->and(rg_row($otherId)->status)->toBe('PENDING');
});

it('validates the request: own account, unknown account, other roles, missing reason, an account that already has the role or is not active', function () {
    [$a, $ah, , , $target] = rg_pair();
    $body = ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Joins the finance team'];

    rg('POST', '', $ah, [...$body, 'user_id' => $a->id])->assertStatus(422)->assertJsonPath('reason_code', 'own_account');
    rg('POST', '', $ah, [...$body, 'user_id' => (string) Str::uuid7()])->assertStatus(404)->assertJsonPath('reason_code', 'user_not_found');
    foreach (['ADMIN', 'DOCTOR', 'NOPE'] as $role) { // SUPER_ADMIN is gated too (H-1): covered below
        rg('POST', '', $ah, [...$body, 'role' => $role])->assertStatus(422)->assertJsonValidationErrorFor('role');
    }
    rg('POST', '', $ah, [...$body, 'reason' => 'no'])->assertStatus(422)->assertJsonValidationErrorFor('reason');
    rg('POST', '', $ah, ['role' => 'FINANCE_OFFICER', 'reason' => 'Joins the finance team'])->assertStatus(422)->assertJsonValidationErrorFor('user_id');
    rg('POST', '', $ah, [...$body, 'user_id' => account(Role::FinanceOfficer)->id])->assertStatus(422)->assertJsonPath('reason_code', 'already_holds_role');
    $suspended = account(Role::SupportAgent);
    $suspended->forceFill(['status' => 'SUSPENDED'])->save();
    rg('POST', '', $ah, [...$body, 'user_id' => $suspended->id])->assertStatus(422)->assertJsonPath('reason_code', 'target_not_active');

    expect(DB::table('role_grant_requests')->count())->toBe(0);
});

it('allows one open request per account and role', function () {
    [, $ah, , $bh, $target] = rg_pair();
    $id = rg_ask($ah, $target);

    rg('POST', '', $bh, ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Asked again by someone else'])->assertStatus(409)->assertJsonPath('reason_code', 'request_already_pending');
    expect(DB::table('role_grant_requests')->count())->toBe(1);

    rg('POST', "/{$id}/cancel", $ah, ['reason' => 'Wrong person, asking again'])->assertOk();
    rg_ask($bh, $target); // after it is closed, a new one is allowed (by the other SUPER_ADMIN this time)
    expect(DB::table('role_grant_requests')->where('status', 'PENDING')->count())->toBe(1);
});

it('lets a different SUPER_ADMIN reject with a reason, and the requester cancel with a reason, each audited', function () {
    [$a, $ah, $b, $bh, $target] = rg_pair();
    $first = rg_ask($ah, $target);

    rg('POST', "/{$first}/reject", $ah, ['reason' => 'I made it, so I cancel'])->assertForbidden()->assertJsonPath('reason_code', 'own_request');
    rg('POST', "/{$first}/reject", $bh)->assertStatus(422)->assertJsonValidationErrorFor('reason');
    rg('POST', "/{$first}/reject", $bh, ['reason' => 'Not on the finance roster'])->assertOk()->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.decision_reason', 'Not on the finance roster');
    expect(rg_row($first))->status->toBe('REJECTED')->decided_by->toBe($b->id);

    $second = rg_ask($bh, $target, 'Asking again with the HR note');
    rg('POST', "/{$second}/cancel", $ah, ['reason' => 'It is not mine to cancel'])->assertForbidden()->assertJsonPath('reason_code', 'not_requester');
    rg('POST', "/{$second}/cancel", $bh)->assertStatus(422)->assertJsonValidationErrorFor('reason');
    rg('POST', "/{$second}/cancel", $bh, ['reason' => 'Asked too early'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    expect(rg_row($second))->status->toBe('CANCELLED')->decided_by->toBe($b->id);

    expect(rg_holds($target))->toBeFalse()
        ->and(rg_audit_actions())->toBe(['rbac.role_grant_requested', 'rbac.role_grant_rejected', 'rbac.role_grant_requested', 'rbac.role_grant_cancelled'])
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_rejected')->value('actor_user_id'))->toBe($b->id)
        ->and(DB::table('notifications')->where('type', 'rbac.role_grant_approved')->count())->toBe(0);
    rg('POST', "/{$first}/approve", $bh)->assertStatus(409)->assertJsonPath('errors.current_status.0', 'REJECTED');
});

it('can still be approved a second before 72 hours, and is expired at exactly 72 hours (inclusive)', function (int $secondsBefore, bool $approved) {
    [, $ah, , , $target] = rg_pair();
    $id = rg_ask($ah, $target);
    $expires = CarbonImmutable::parse(rg_row($id)->expires_at);
    expect($expires->equalTo(now()->addHours(72)))->toBeTrue();

    // Signing in moves the clock (a step-up waits 31 s), so the approver signs in 90 s early, then the clock is set exactly.
    $this->travelTo($expires->subSeconds(90));
    [, $bh] = admin_session(Role::SuperAdmin);
    $this->travelTo($expires->subSeconds($secondsBefore));

    $response = rg('POST', "/{$id}/approve", $bh);
    if ($approved) {
        $response->assertOk()->assertJsonPath('data.status', 'APPROVED');
        expect(rg_holds($target))->toBeTrue();
    } else {
        $response->assertStatus(409)->assertJsonPath('reason_code', 'request_expired');
        expect(rg_holds($target))->toBeFalse()->and(rg_row($id)->status)->toBe('EXPIRED')
            ->and(rg_audit_actions())->toBe(['rbac.role_grant_requested', 'rbac.role_grant_expired'])
            ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_expired')->value('actor_user_id'))->toBeNull(); // the platform expired it, not the approver
        rg('POST', "/{$id}/approve", $bh)->assertStatus(409)->assertJsonPath('reason_code', 'request_already_decided');
    }
})->with([
    'one second before' => [1, true],
    'exactly 72 hours' => [0, false],
    'one second after' => [-1, false],
]);

it('refuses to reject or cancel a request that has expired, and records the expiry once', function (string $action) {
    config(['authentication.access_token_minutes' => 60 * 24 * 4]); // the requester's own token must still be valid after 72 hours
    [, $ah, $aSecret] = admin_session(Role::SuperAdmin);
    [, $bh, $bSecret] = admin_session(Role::SuperAdmin);
    $target = account(Role::SupportAgent);
    $id = rg_ask($ah, $target);
    $expires = CarbonImmutable::parse(rg_row($id)->expires_at);
    $this->travelTo($expires->subSeconds(120));
    rg_step_up($aSecret, $ah); // a step-up lasts five minutes, so both are made again just before
    rg_step_up($bSecret, $bh);
    $this->travelTo($expires);

    rg('POST', "/{$id}/{$action}", $action === 'reject' ? $bh : $ah, ['reason' => 'Too late to matter now'])->assertStatus(409)->assertJsonPath('reason_code', 'request_expired');

    expect(rg_row($id)->status)->toBe('EXPIRED')->and(rg_audit_actions())->toBe(['rbac.role_grant_requested', 'rbac.role_grant_expired']);
})->with(['reject', 'cancel']);

it('expires old requests in the sweep, once, audits each, and lists them as EXPIRED before the sweep runs', function () {
    [$a, $ah, , $bh, $target] = rg_pair();
    $id = rg_ask($ah, $target);
    $fresh = account(Role::Moderator);
    $freshId = rg_ask($ah, $fresh); // made at the same time; both expire together, so make a later one below
    $this->travelTo(now()->addHours(71));
    $late = account(Role::SupportAgent);
    [, $ah2] = admin_session(Role::SuperAdmin);
    $lateId = rg_ask($ah2, $late);

    $this->travelTo(CarbonImmutable::parse(rg_row($id)->expires_at)->addMinute());
    [, $bh] = admin_session(Role::SuperAdmin);
    // Before the sweep the stored status is PENDING, but the list says what is true.
    expect(rg_row($id)->status)->toBe('PENDING');
    $list = rg_read('?status=EXPIRED', $bh)->assertOk();
    expect(collect($list->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect([$id, $freshId])->sort()->values()->all())
        ->and(collect($list->json('data'))->pluck('can_approve')->unique()->all())->toBe([false]);
    expect(collect(rg_read('?status=PENDING', $bh)->json('data'))->pluck('id')->all())->toBe([$lateId]);

    expect(app(RoleGrantRequests::class)->expireDue())->toBe(2);
    expect(rg_row($id)->status)->toBe('EXPIRED')->and(rg_row($freshId)->status)->toBe('EXPIRED')->and(rg_row($lateId)->status)->toBe('PENDING')
        ->and(rg_audit_actions())->toBe(['rbac.role_grant_requested', 'rbac.role_grant_requested', 'rbac.role_grant_requested', 'rbac.role_grant_expired', 'rbac.role_grant_expired'])
        ->and(rg_holds($target))->toBeFalse();
    expect(app(RoleGrantRequests::class)->expireDue())->toBe(0); // nothing twice

    // The artisan command does the same job.
    $this->travelTo(CarbonImmutable::parse(rg_row($lateId)->expires_at)->addMinute());
    expect(Artisan::call('rbac:expire-grant-requests'))->toBe(0)->and(rg_row($lateId)->status)->toBe('EXPIRED');
});

it('lets a new request replace an expired one that the sweep has not closed yet', function () {
    [, $ah, , , $target] = rg_pair();
    $old = rg_ask($ah, $target);
    $this->travelTo(CarbonImmutable::parse(rg_row($old)->expires_at)->addMinute());
    [, $ah2] = admin_session(Role::SuperAdmin);

    $new = rg_ask($ah2, $target);

    expect(rg_row($old)->status)->toBe('EXPIRED')->and(rg_row($new)->status)->toBe('PENDING')->and(rg_audit_actions())->toContain('rbac.role_grant_expired');
});

it('leaves a request pending with only one active SUPER_ADMIN: no bypass, it expires, and nobody is notified', function () {
    [$a, $ah] = admin_session(Role::SuperAdmin);
    $target = account(Role::SupportAgent);
    $id = rg_ask($ah, $target);

    rg('POST', "/{$id}/approve", $ah)->assertForbidden()->assertJsonPath('reason_code', 'self_approval');
    expect(DB::table('notifications')->where('type', 'rbac.role_grant_requested')->count())->toBe(0)->and(rg_holds($target))->toBeFalse();

    $this->travelTo(CarbonImmutable::parse(rg_row($id)->expires_at)->addMinute());
    app(RoleGrantRequests::class)->expireDue();

    expect(rg_row($id)->status)->toBe('EXPIRED')->and(rg_holds($target))->toBeFalse()->and(rg_holds($a, 'SUPER_ADMIN'))->toBeTrue(); // still a SUPER_ADMIN, still no FINANCE_OFFICER for the target
});

it('does not approve for a requester who has since lost SUPER_ADMIN or been suspended, nor for a suspended grantee', function (string $case) {
    [$a, $ah, , $bh, $target] = rg_pair();
    $third = account(Role::SuperAdmin);
    $id = rg_ask($ah, $target);

    match ($case) {
        'demoted' => app(RoleAssignment::class)->revokeApproved($a, Role::SuperAdmin),
        'suspended' => $a->forceFill(['status' => 'SUSPENDED'])->save(),
        'grantee suspended' => $target->forceFill(['status' => 'SUSPENDED'])->save(),
    };

    rg('POST', "/{$id}/approve", $bh)->assertStatus(409)->assertJsonPath('reason_code', $case === 'grantee suspended' ? 'target_not_eligible' : 'requester_not_eligible');

    expect(rg_holds($target))->toBeFalse()->and(rg_row($id)->status)->toBe('PENDING');
    // Another SUPER_ADMIN can still reject it.
    rg('POST', "/{$id}/reject", $bh, ['reason' => 'The requester is gone'])->assertOk();
    expect($third->exists)->toBeTrue();
})->with(['demoted', 'suspended', 'grantee suspended']);

it('lists and shows requests with what the caller may do', function () {
    [$a, $ah, , $bh, $target] = rg_pair();
    $id = rg_ask($ah, $target);

    $asRequester = rg_read('?status=PENDING&per_page=10', $ah)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
        ->assertJsonStructure(['data' => [['id', 'role', 'action', 'status', 'target' => ['id', 'email'], 'requested_by' => ['id', 'email'], 'request_reason', 'expires_at', 'decided_by', 'decided_at', 'decision_reason', 'created_at', 'can_approve', 'can_reject', 'can_cancel']]]);
    expect($asRequester->json('data.0'))->toMatchArray(['can_approve' => false, 'can_reject' => false, 'can_cancel' => true]);
    expect(rg_read("/{$id}", $bh)->assertOk()->json('data'))->toMatchArray(['status' => 'PENDING', 'can_approve' => true, 'can_reject' => true, 'can_cancel' => false]);
    rg_read('?status=APPROVED', $bh)->assertOk()->assertJsonPath('meta.total', 0);
    rg_read('?status=BOGUS', $bh)->assertStatus(422);
    rg_read('/'.Str::uuid7(), $bh)->assertNotFound();
    rg_read('/not-a-uuid', $bh)->assertNotFound();
});

it('enforces the rules in PostgreSQL too', function () {
    [$a, , $b, , $target] = rg_pair();
    $row = fn (array $over = []) => [
        'id' => (string) Str::uuid7(), 'target_user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'status' => 'PENDING', 'requested_by' => $a->id, 'request_reason' => 'Joins finance',
        'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now(), ...$over,
    ];
    $refused = function (callable $do): void {
        try {
            DB::transaction($do);
            $this->fail('PostgreSQL accepted it');
        } catch (QueryException $e) {
            expect($e->getCode())->toBeIn(['23514', '23505', '42501']); // CHECK, unique, or the app role's missing DELETE
        }
    };

    $refused(fn () => DB::table('role_grant_requests')->insert($row(['requested_by' => $target->id])));                       // not for yourself
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['role' => 'ADMIN'])));                                   // only the gated roles
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['action' => 'REVOKE'])));                                // REVOKE is only for SUPER_ADMIN
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['action' => 'DELETE', 'role' => 'SUPER_ADMIN'])));      // GRANT or REVOKE only
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'APPROVED', 'decided_by' => $a->id, 'decided_at' => now()]))); // approved by the requester
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'APPROVED', 'decided_by' => $target->id, 'decided_at' => now()]))); // approved by the grantee
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'APPROVED', 'decided_by' => $b->id, 'decided_at' => now()->addHours(73)]))); // approved after it expired
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'REJECTED', 'decided_by' => $b->id, 'decided_at' => now()]))); // rejected without a reason
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'REJECTED', 'decided_by' => $a->id, 'decided_at' => now(), 'decision_reason' => 'x']))); // rejected by the requester
    $refused(fn () => DB::table('role_grant_requests')->insert($row(['status' => 'CANCELLED', 'decided_by' => $b->id, 'decided_at' => now(), 'decision_reason' => 'x']))); // cancelled by someone else

    DB::table('role_grant_requests')->insert($row());
    $refused(fn () => DB::table('role_grant_requests')->insert($row())); // a second open request for the same account and role

    $id = DB::table('role_grant_requests')->value('id');
    $refused(fn () => DB::table('role_grant_requests')->where('id', $id)->update(['requested_by' => $b->id])); // the terms never change
    $refused(fn () => DB::table('role_grant_requests')->where('id', $id)->update(['expires_at' => now()->addYear()]));
    $refused(fn () => DB::table('role_grant_requests')->where('id', $id)->update(['action' => 'REVOKE']));
    $refused(fn () => DB::table('role_grant_requests')->where('id', $id)->delete());
    DB::table('role_grant_requests')->where('id', $id)->update(['status' => 'REJECTED', 'decided_by' => $b->id, 'decided_at' => now(), 'decision_reason' => 'No', 'updated_at' => now()]);
    $refused(fn () => DB::table('role_grant_requests')->where('id', $id)->update(['status' => 'PENDING', 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null])); // final
    expect(RoleGrantRequest::query()->findOrFail($id)->status)->toBe('REJECTED');
});

/*
 * sec-financegrant H-1: SUPER_ADMIN is a gated role too. One SUPER_ADMIN cannot mint a second account to approve its own requests, nor remove
 * the honest SUPER_ADMINs who would see the notices.
 */

it('grants SUPER_ADMIN only through a request a different SUPER_ADMIN approves; the puppet route is closed', function () {
    [$a, $ah, $b, $bh, $target] = rg_pair();
    $id = (string) rg('POST', '', $ah, ['user_id' => $target->id, 'role' => 'SUPER_ADMIN', 'reason' => 'Second on-call admin'])->assertCreated()
        ->assertJsonPath('data.role', 'SUPER_ADMIN')->assertJsonPath('data.action', 'GRANT')->json('data.id');
    expect(rg_holds($target, 'SUPER_ADMIN'))->toBeFalse();

    rg('POST', "/{$id}/approve", $ah)->assertForbidden()->assertJsonPath('reason_code', 'self_approval');
    expect(rg_holds($target, 'SUPER_ADMIN'))->toBeFalse();

    rg('POST', "/{$id}/approve", $bh)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    expect(rg_holds($target, 'SUPER_ADMIN'))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_assigned')->where('subject_id', $target->id)->value('actor_user_id'))->toBe($b->id);
});

it('removes SUPER_ADMIN only through a REVOKE request a different SUPER_ADMIN approves', function () {
    [$a, $ah, $b, $bh] = rg_pair();
    $c = account(Role::SuperAdmin);

    $id = (string) rg('POST', '', $ah, ['user_id' => $c->id, 'role' => 'SUPER_ADMIN', 'action' => 'REVOKE', 'reason' => 'Leaves the company'])->assertCreated()
        ->assertJsonPath('data.action', 'REVOKE')->json('data.id');
    expect(rg_holds($c, 'SUPER_ADMIN'))->toBeTrue();
    rg('POST', "/{$id}/approve", $ah)->assertForbidden()->assertJsonPath('reason_code', 'self_approval');

    rg('POST', "/{$id}/approve", $bh)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    expect(rg_holds($c, 'SUPER_ADMIN'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_revoked')->where('subject_id', $c->id)->value('actor_user_id'))->toBe($b->id)
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_approved')->value('changes'))->toContain('REVOKE');
    // The removed SUPER_ADMIN is told generically, the remaining ones too.
    expect(DB::table('notifications')->where('type', 'rbac.role_grant_approved')->value('notifiable_id'))->toBe($c->id)
        ->and(DB::table('notifications')->where('type', 'rbac.role_grant_approved_admin')->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('validates REVOKE: only for SUPER_ADMIN, only for a holder, and a holder who lost the role meanwhile is not approved', function () {
    [, $ah, , $bh, $target] = rg_pair();
    $finance = account(Role::FinanceOfficer);
    $c = account(Role::SuperAdmin);

    rg('POST', '', $ah, ['user_id' => $finance->id, 'role' => 'FINANCE_OFFICER', 'action' => 'REVOKE', 'reason' => 'Left finance'])->assertStatus(422)->assertJsonPath('reason_code', 'revoke_not_gated');
    rg('POST', '', $ah, ['user_id' => $target->id, 'role' => 'SUPER_ADMIN', 'action' => 'REVOKE', 'reason' => 'Never was one'])->assertStatus(422)->assertJsonPath('reason_code', 'does_not_hold_role');
    rg('POST', '', $ah, ['user_id' => $c->id, 'role' => 'SUPER_ADMIN', 'action' => 'BOGUS', 'reason' => 'Bad action'])->assertStatus(422);

    $id = (string) rg('POST', '', $ah, ['user_id' => $c->id, 'role' => 'SUPER_ADMIN', 'action' => 'REVOKE', 'reason' => 'Leaves the company'])->assertCreated()->json('data.id');
    app(RoleAssignment::class)->revokeApproved($c, Role::SuperAdmin); // removed by another path meanwhile (shell)
    rg('POST', "/{$id}/approve", $bh)->assertStatus(409)->assertJsonPath('reason_code', 'target_not_eligible');
    expect(rg_row($id)->status)->toBe('PENDING');
});

/* sec-financegrant M-2: one account never holds SUPER_ADMIN and FINANCE_OFFICER. */

it('refuses a request that would give one account SUPER_ADMIN and FINANCE_OFFICER, both ways, with 422', function () {
    [, $ah, $b] = rg_pair();
    $finance = account(Role::FinanceOfficer);

    rg('POST', '', $ah, ['user_id' => $b->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Also does payouts'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrorFor('role');
    rg('POST', '', $ah, ['user_id' => $finance->id, 'role' => 'SUPER_ADMIN', 'reason' => 'Promote finance lead'])->assertStatus(422)->assertJsonValidationErrorFor('role');

    expect(DB::table('role_grant_requests')->count())->toBe(0)->and(rg_holds($b))->toBeFalse()->and(rg_holds($finance, 'SUPER_ADMIN'))->toBeFalse();
});

it('refuses at approval the second of two pending grants that together would combine the roles, and nothing changes', function () {
    [, $ah, , $bh, $target] = rg_pair();
    $finance = rg_ask($ah, $target);
    $super = (string) rg('POST', '', $ah, ['user_id' => $target->id, 'role' => 'SUPER_ADMIN', 'reason' => 'Promote as well'])->assertCreated()->json('data.id');

    rg('POST', "/{$finance}/approve", $bh)->assertOk();
    rg('POST', "/{$super}/approve", $bh)->assertStatus(422)->assertJsonValidationErrorFor('role');

    expect(rg_holds($target))->toBeTrue()->and(rg_holds($target, 'SUPER_ADMIN'))->toBeFalse()->and(rg_row($super)->status)->toBe('PENDING');
});

/* sec-financegrant L-2: decisions are timed by the database clock. */

it('times requests and decisions by the database clock when no test clock is set', function () {
    [, , $b, , $target] = rg_pair();
    $a = account(Role::SuperAdmin);
    $this->travelBack();

    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        $queries[] = $q->sql;
    });
    $request = app(RoleGrantRequests::class)->request($a, $target->id, Role::FinanceOfficer, 'Joins the finance team');
    $dbNow = CarbonImmutable::parse((string) DB::selectOne('SELECT clock_timestamp() AS now')->now);

    expect(collect($queries)->contains(fn (string $sql) => str_contains($sql, 'clock_timestamp()')))->toBeTrue()
        ->and(abs($request->created_at->diffInSeconds($dbNow)))->toBeLessThan(5)
        ->and($request->created_at->diffInHours($request->expires_at))->toEqual(72.0);

    app(RoleGrantRequests::class)->approve($request->id, $b, null);
    $row = rg_row($request->id);
    expect(CarbonImmutable::parse($row->decided_at)->lessThan(CarbonImmutable::parse($row->expires_at)))->toBeTrue()
        ->and(app(DatabaseClock::class)->now()->greaterThanOrEqualTo(CarbonImmutable::parse($row->decided_at)))->toBeTrue();
});

/* First SUPER_ADMINs come from the shell only (H-1). */

it('bootstraps SUPER_ADMIN from the shell only while fewer than two are active, audited and announced', function () {
    $first = account(Role::SupportAgent);
    $second = account(Role::Patient);
    $third = account(Role::Patient);

    $this->artisan('rbac:bootstrap-super-admin', ['email' => $first->email])->assertExitCode(2); // --reason is required
    $this->artisan('rbac:bootstrap-super-admin', ['email' => $first->email, '--reason' => 'Initial set-up'])->assertSuccessful();
    $this->artisan('rbac:bootstrap-super-admin', ['email' => $second->email, '--reason' => 'Second approver'])->assertSuccessful();
    $this->artisan('rbac:bootstrap-super-admin', ['email' => $third->email, '--reason' => 'A third one'])->assertFailed();

    expect(rg_holds($first, 'SUPER_ADMIN'))->toBeTrue()->and(rg_holds($second, 'SUPER_ADMIN'))->toBeTrue()->and(rg_holds($third, 'SUPER_ADMIN'))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'rbac.super_admin_bootstrapped')->whereNull('actor_user_id')->count())->toBe(2)
        ->and(DB::table('notifications')->where('type', 'rbac.role_grant_approved_admin')->where('notifiable_id', $first->id)->count())->toBe(1);
});

it('records the OS user, host and optional operator that ran the bootstrap (A-L1)', function () {
    $first = account(Role::Patient);
    $second = account(Role::Patient);

    $this->artisan('rbac:bootstrap-super-admin', ['email' => $first->email, '--reason' => 'Initial set-up', '--operator' => '  Ops ticket OPS-12  '])->assertSuccessful();
    $this->artisan('rbac:bootstrap-super-admin', ['email' => $second->email, '--reason' => 'Second approver'])->assertSuccessful();

    $rows = DB::table('audit_logs')->where('action', 'rbac.super_admin_bootstrapped')->get()
        ->keyBy('subject_id')->map(fn ($row) => json_decode((string) $row->changes, true));
    expect($rows[$first->id]['os_user'])->toBeString()->not->toBe('')
        ->and($rows[$first->id]['host'])->toBe(gethostname())
        ->and($rows[$first->id]['operator'])->toBe('Ops ticket OPS-12')
        ->and($rows[$second->id]['operator'])->toBeNull();
});

it('does not bootstrap a FINANCE_OFFICER, an ADMIN or a suspended account', function () {
    $finance = account(Role::FinanceOfficer);
    $admin = account(Role::Admin);
    $suspended = account(Role::Patient);
    $suspended->forceFill(['status' => 'SUSPENDED'])->save();

    foreach ([$finance, $admin, $suspended] as $user) {
        $this->artisan('rbac:bootstrap-super-admin', ['email' => $user->email, '--reason' => 'Should be refused'])->assertFailed();
        expect(rg_holds($user, 'SUPER_ADMIN'))->toBeFalse();
    }
    expect(DB::table('audit_logs')->where('action', 'rbac.super_admin_bootstrapped')->count())->toBe(0);
});
