<?php

use App\Modules\Authentication\Services\MfaReset;
use App\Modules\Authentication\Services\MfaService;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleGrantNotices;
use App\Modules\Rbac\Services\RoleGrantRequests;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/* 6P-4 (reviews 6W-10 m-2, 6W-11 m-4): new recovery codes, the password again at setup, and an administrator's reset. */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    $this->messages = fake_messages();
});

function mfa_reset(array $headers, User $target, ?string $key = null, array $body = ['reason' => 'Lost the phone and the codes']): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/admin/users/{$target->id}/mfa-reset", $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function approve_reset(string $id, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/admin/role-grant-requests/{$id}/approve", [], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

function new_codes(array $headers, string $password = TEST_PASSWORD): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/mfa/recovery-codes', ['current_password' => $password], $headers);
}

/** Signs in with password and second factor; returns the answer of the second step. */
function second_factor(User $user, array $factor): TestResponse
{
    app('auth')->forgetGuards();
    $challenge = native_login($user)->assertOk()->json('data.mfa_challenge_id');
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $challenge, ...$factor]);
}

it('replaces the recovery codes only with the password and a fresh step-up, and the old ones stop working', function () {
    $user = account(Role::Admin);
    [$secret, $old, $access] = enroll_mfa($user);

    new_codes(bearer($access))->assertUnauthorized()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    $this->travel(31)->seconds();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/mfa/step-up', ['code' => current_totp($secret)], bearer($access))->assertOk();
    new_codes(bearer($access), 'wrong-password')->assertStatus(422)->assertJsonValidationErrorFor('current_password');
    expect(DB::table('security_events')->where('event_type', 'PASSWORD_CHECK_FAILED')->count())->toBe(1);

    $fresh = new_codes(bearer($access))->assertOk()->json('data.recovery_codes');

    expect($fresh)->toHaveCount(count($old))->and(array_intersect($fresh, $old))->toBe([])
        ->and(DB::table('security_events')->where('event_type', 'RECOVERY_CODES_REGENERATED')->count())->toBe(1);
    second_factor($user, ['recovery_code' => $old[0]])->assertStatus(422);
    second_factor($user, ['recovery_code' => $fresh[0]])->assertOk();
    $stored = (string) json_encode([DB::table('audit_logs')->get(), DB::table('security_events')->get(), DB::table('mfa_factors')->get()]);
    expect($stored)->not->toContain($fresh[1]);
});

it('asks for the current password before it starts two-step setup', function () {
    $user = account(Role::Admin);
    $limited = bearer(native_login($user)->json('data.tokens.access_token'));
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/auth/mfa/totp/setup', [], $limited)->assertStatus(422)->assertJsonValidationErrorFor('current_password');
    $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => 'wrong-password'], $limited)->assertStatus(422);
    expect(DB::table('mfa_factors')->count())->toBe(0);
    $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD], $limited)->assertOk()->assertJsonStructure(['data' => ['secret']]);
});

it('lets a SUPER_ADMIN reset a staff member, ends their sessions and makes them enrol again, whatever their role', function (Role $role) {
    [$admin, $headers] = admin_session(Role::SuperAdmin);
    $watcher = account(Role::SuperAdmin);
    $target = account($role);
    [, $codes, $access] = enroll_mfa($target);
    app('auth')->forgetGuards();
    $refresh = second_factor($target, ['recovery_code' => $codes[0]])->assertOk()->json('data.tokens.refresh_token');
    $key = (string) Str::uuid7();

    mfa_reset($headers, $target, $key)->assertOk()->assertExactJson(['success' => true, 'data' => ['status' => 'RESET', 'request_id' => null, 'setup_url' => null],
        'message' => 'Two-step verification was reset. The person sets it up again at the next sign-in.', 'meta' => []]);
    mfa_reset($headers, $target, $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', bearer($access))->assertUnauthorized();
    $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $refresh])->assertUnauthorized();
    $next = native_login($target)->assertOk()->json('data');
    expect($next)->not->toHaveKey('mfa_challenge_id')->and($next['tokens']['refresh_token'] ?? null)->toBeNull();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', bearer($next['tokens']['access_token']))->assertUnauthorized()->assertJsonPath('code', 'MFA_REQUIRED');

    expect(DB::table('mfa_factors')->where('user_id', $target->id)->first(['confirmed_at', 'recovery_codes_hashed']))->toEqual((object) ['confirmed_at' => null, 'recovery_codes_hashed' => null])
        ->and(DB::table('audit_logs')->where('action', 'user.mfa_reset')->where('actor_user_id', $admin->id)->count())->toBe(1)
        ->and(DB::table('security_events')->where('event_type', 'MFA_RESET')->where('user_id', $target->id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'rbac.mfa_reset')->pluck('notifiable_id')->all())->toBe([$target->id])
        ->and(DB::table('notifications')->where('type', 'rbac.mfa_reset_admin')->pluck('notifiable_id')->all())->toContain($watcher->id, $admin->id)
        ->and(collect($this->messages->notices)->filter(fn (array $n) => str_contains($n['notice'], 'was reset'))->pluck('destination')->all())->toEqualCanonicalizing(array_values(array_filter([$target->email, $target->mobile_e164])));

    // Enrolling again gives full access and clears what was owed.
    $limited = bearer($next['tokens']['access_token']);
    app('auth')->forgetGuards();
    $secret = $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD], $limited)->assertOk()->json('data.secret');
    $full = $this->postJson('/api/v1/auth/mfa/totp/confirm', ['code' => current_totp($secret)], $limited)->assertOk()->json('data.tokens.access_token');
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', bearer($full))->assertOk();
    expect(DB::table('mfa_factors')->where('user_id', $target->id)->value('reset_at'))->toBeNull();
})->with([Role::Admin, Role::ClinicStaff, Role::Doctor]);

it('needs a second SUPER_ADMIN for a Finance or SUPER_ADMIN account', function (Role $role) {
    [$first, $headers] = admin_session(Role::SuperAdmin);
    [$second, $others] = admin_session(Role::SuperAdmin);
    $target = account($role);
    [, , $access] = enroll_mfa($target);

    $id = mfa_reset($headers, $target)->assertStatus(202)->assertJsonPath('data.status', 'PENDING_SECOND_APPROVAL')->json('data.request_id');
    mfa_reset($others, $target)->assertStatus(409)->assertJsonPath('reason_code', 'request_already_pending');
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', bearer($access))->assertOk(); // nothing happened yet

    approve_reset($id, $headers)->assertForbidden();
    approve_reset($id, $others)->assertOk()->assertJsonPath('data.action', 'MFA_RESET')->assertJsonPath('data.status', 'APPROVED');
    approve_reset($id, $others)->assertStatus(409);

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me', bearer($access))->assertUnauthorized();
    expect(DB::table('mfa_factors')->where('user_id', $target->id)->value('confirmed_at'))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'user.mfa_reset')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'rbac.mfa_reset')->count())->toBe(1)
        ->and(User::query()->findOrFail($target->id)->hasRole($role->value))->toBeTrue();
})->with([Role::FinanceOfficer, Role::SuperAdmin]);

it('refuses everyone but an active SUPER_ADMIN with a step-up, and says nothing about whether an account exists', function () {
    $target = account(Role::Admin);
    enroll_mfa($target);
    $ghost = (new User)->forceFill(['id' => (string) Str::uuid7()]);

    foreach ([Role::Admin, Role::SupportAgent, Role::FinanceOfficer] as $role) {
        [, $headers] = admin_session($role);
        mfa_reset($headers, $target)->assertForbidden();
        mfa_reset($headers, $ghost)->assertForbidden();
    }
    [, $cold] = admin_session(Role::SuperAdmin, stepUp: false);
    mfa_reset($cold, $target)->assertUnauthorized()->assertJsonPath('code', 'STEP_UP_REQUIRED');
    fresh_session();
    $this->postJson("/api/v1/admin/users/{$target->id}/mfa-reset", ['reason' => 'No sign-in'])->assertUnauthorized();

    expect(DB::table('mfa_factors')->where('user_id', $target->id)->value('confirmed_at'))->not->toBeNull();
});

it('refuses yourself, a patient, an account without two-step, and a request without reason or key', function () {
    [$admin, $headers] = admin_session(Role::SuperAdmin);
    $patient = patient_account();
    enroll_mfa($patient);

    mfa_reset($headers, $admin)->assertStatus(422)->assertJsonValidationErrorFor('user_id');
    mfa_reset($headers, $patient)->assertStatus(422)->assertJsonValidationErrorFor('user_id');
    mfa_reset($headers, account(Role::Admin))->assertStatus(409)->assertJsonPath('reason_code', 'mfa_not_enrolled');
    mfa_reset($headers, account(Role::FinanceOfficer))->assertStatus(409)->assertJsonPath('reason_code', 'mfa_not_enrolled');
    mfa_reset($headers, $patient, body: [])->assertStatus(422);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/users/{$patient->id}/mfa-reset", ['reason' => 'No key at all'], $headers)->assertStatus(400);
    expect(DB::table('role_grant_requests')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'user.mfa_reset')->count())->toBe(0);
});

it('refuses a second factor that was waiting when the reset happened', function () {
    [, $headers] = admin_session(Role::SuperAdmin);
    $target = account(Role::Admin);
    [, $codes] = enroll_mfa($target);
    app('auth')->forgetGuards();
    $challenge = native_login($target)->json('data.mfa_challenge_id');

    mfa_reset($headers, $target)->assertOk();
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $challenge, 'recovery_code' => $codes[0]])->assertStatus(422);
});

it('limits password guesses at two-step setup per account, without spending the address\'s sign-in budget', function () {
    $user = account(Role::Admin);
    $limited = bearer(native_login($user)->json('data.tokens.access_token'));
    app('auth')->forgetGuards();

    foreach (range(1, 5) as $try) {
        $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => 'wrong-password'], $limited)->assertStatus(422);
    }
    $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD], $limited)->assertStatus(429);

    // 25 setups from one address, more than its sign-in limit of 20 a minute, and another person there still signs in.
    foreach (range(1, 5) as $person) {
        app('auth')->forgetGuards();
        $other = bearer(native_login(account(Role::Admin))->assertOk()->json('data.tokens.access_token'));
        app('auth')->forgetGuards();
        foreach (range(1, 5) as $try) {
            $this->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD], $other)->assertOk();
        }
    }
    app('auth')->forgetGuards();
    native_login(account(Role::Admin))->assertOk();
});

/* Review 6P-4 m-2 to m-5 and nits n-1, n-3, n-4. */

function set_roles(array $headers, User $target, array $roles): TestResponse
{
    app('auth')->forgetGuards();

    return test()->putJson("/api/v1/admin/users/{$target->id}/roles", ['roles' => $roles, 'reason' => 'Team change'], $headers);
}

it('still needs two people to reset an account that lost FINANCE_OFFICER in the last 30 days', function (array $kept) {
    [, $headers] = admin_session(Role::SuperAdmin);
    [, $others] = admin_session(Role::SuperAdmin);
    $target = account(Role::FinanceOfficer);
    enroll_mfa($target);
    set_roles($headers, $target, $kept)->assertOk();

    $id = mfa_reset($headers, $target)->assertStatus(202)->json('data.request_id');
    expect(DB::table('mfa_factors')->where('user_id', $target->id)->value('confirmed_at'))->not->toBeNull()
        ->and(DB::table('role_grant_requests')->where('id', $id)->value('role'))->toBe('FINANCE_OFFICER');
    approve_reset($id, $headers)->assertForbidden();
    approve_reset($id, $others)->assertOk();
    expect(DB::table('mfa_factors')->where('user_id', $target->id)->value('confirmed_at'))->toBeNull();
})->with([
    'no role left' => [[]],
    'another staff role' => [['SUPPORT_AGENT']],
]);

it('resets in one step again 30 days after the role was removed, and tells whoever approves the grant about it', function () {
    [, $headers] = admin_session(Role::SuperAdmin);
    $target = account(Role::FinanceOfficer);
    enroll_mfa($target);
    set_roles($headers, $target, ['SUPPORT_AGENT'])->assertOk();
    $this->travel(31)->days();
    [, $headers] = admin_session(Role::SuperAdmin);
    [, $approver] = admin_session(Role::SuperAdmin);

    mfa_reset($headers, $target)->assertOk();
    app('auth')->forgetGuards();
    $id = $this->postJson('/api/v1/admin/role-grant-requests', ['user_id' => $target->id, 'role' => 'FINANCE_OFFICER', 'reason' => 'Back in finance'], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertCreated()->json('data.id');
    $resetAt = now()->utc()->toIso8601ZuluString();
    app('auth')->forgetGuards();

    $this->getJson("/api/v1/admin/role-grant-requests/{$id}", $approver)->assertOk()->assertJsonPath('data.target_mfa_reset_at', $resetAt);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/role-grant-requests', $approver)->assertOk()->assertJsonPath('data.0.target_mfa_reset_at', $resetAt);
});

it('tells the owner of a Finance or SUPER_ADMIN account when a reset is requested', function () {
    [, $headers] = admin_session(Role::SuperAdmin);
    $target = account(Role::FinanceOfficer);
    enroll_mfa($target);

    mfa_reset($headers, $target)->assertStatus(202);

    expect(DB::table('notifications')->where('type', 'rbac.mfa_reset_requested')->pluck('notifiable_id')->all())->toBe([$target->id]);
});

it('tells the owner when new recovery codes are made, without any code', function () {
    $user = account(Role::Admin);
    [$secret, , $access] = enroll_mfa($user);
    $this->travel(31)->seconds();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/mfa/step-up', ['code' => current_totp($secret)], bearer($access))->assertOk();
    $codes = new_codes(bearer($access))->assertOk()->json('data.recovery_codes');

    $notices = collect($this->messages->notices)->filter(fn (array $n) => str_contains($n['notice'], 'New recovery codes'));
    expect($notices->pluck('destination')->all())->toContain($user->email)->and((string) json_encode($notices->values()))->not->toContain($codes[0]);
});

it('says where to set two-step verification up again: sign-in answer, reset answer and notice', function () {
    config(['authentication.mfa.setup_url' => 'https://admin.example.test']);
    [, $headers] = admin_session(Role::SuperAdmin);
    $doctor = account(Role::Doctor);
    enroll_mfa($doctor);

    mfa_reset($headers, $doctor)->assertOk()->assertJsonPath('data.setup_url', 'https://admin.example.test');
    app('auth')->forgetGuards();
    native_login($doctor)->assertOk()->assertJsonPath('data.mfa', ['setup_required' => true, 'setup_url' => 'https://admin.example.test']);
    app('auth')->forgetGuards();
    native_login(patient_account())->assertOk()->assertJsonPath('data.mfa', ['setup_required' => false, 'setup_url' => null]);

    expect(collect($this->messages->notices)->pluck('notice')->implode(' '))->toContain('Set it up here: https://admin.example.test');
});

it('refuses a code confirmed right after a reset, before any new setup, without a server error', function () {
    [, $headers] = admin_session(Role::SuperAdmin);
    $target = account(Role::Admin);
    enroll_mfa($target);
    mfa_reset($headers, $target)->assertOk();
    app('auth')->forgetGuards();
    $limited = bearer(native_login($target)->json('data.tokens.access_token'));
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/auth/mfa/totp/confirm', ['code' => '123456'], $limited)->assertStatus(422);
});

it('calls it two-step sign-in in its notices and refusals', function (string $class) {
    expect(file_get_contents((new ReflectionClass($class))->getFileName()))->not->toContain('two-step verification')->not->toContain('Two-step verification');
})->with([MfaReset::class, MfaService::class, RoleGrantNotices::class, RoleGrantRequests::class]);
