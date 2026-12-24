<?php

use App\Modules\Authentication\Services\MfaService;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * review-book2 B-3: a browser session opened before the account got a role that needs two-step sign-in is limited from the next
 * request; phones are limited at their next token renewal.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
});

/** A request from the browser session, with the user read again as a new request would. */
function web(string $method, string $uri, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$uri, $data, ['Origin' => WEB_ORIGIN]);
}

function grant_role(User $user, Role $role): void
{
    app(AssignsRoles::class)->assign($user->fresh(), $role);
}

/** Two-step sign-in turned on from another device: nothing in this browser session changes. */
function enroll_elsewhere(User $user): string
{
    $mfa = app(MfaService::class);
    $secret = $mfa->startEnrollment($user)['secret'];
    $mfa->confirmEnrollment($user, current_totp($secret));

    return $secret;
}

/** Password then code, in the browser. */
function web_sign_in_with_code(User $user, string $secret): void
{
    test()->travel(31)->seconds();
    $challenge = web('POST', 'auth/login', ['identifier' => $user->email, 'password' => TEST_PASSWORD])->assertOk()->json('data.mfa_challenge_id');
    web('POST', 'auth/mfa/verify', ['mfa_challenge_id' => $challenge, 'code' => current_totp($secret)])->assertOk();
}

it('limits a browser session from the request after it accepts a manager invitation', function () {
    [$clinicId, , $manager] = clinic_with_manager();
    $person = patient_account();
    $this->postJson("/api/v1/clinics/{$clinicId}/members", ['email' => $person->email, 'member_role' => 'CLINIC_MANAGER'], $manager)->assertCreated();
    cookie_session($person);
    web('GET', 'auth/me')->assertOk();

    $id = web('GET', 'me/clinic-invitations')->assertOk()->json('data.0.id');
    web('POST', "me/clinic-invitations/{$id}/accept")->assertOk();

    web('GET', 'auth/me')->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
    web('GET', "clinics/{$clinicId}/management")->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
    web('POST', 'broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => "private-user.{$person->id}"])->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
    web('POST', 'auth/logout')->assertOk();
});

it('gives the limited browser session full access again once it sets two-step sign-in up', function () {
    $person = account(Role::Patient);
    cookie_session($person);
    grant_role($person, Role::ClinicManager);
    web('GET', 'auth/me')->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');

    $secret = web('POST', 'auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD])->assertOk()->json('data.secret');
    web('POST', 'auth/mfa/totp/confirm', ['code' => current_totp($secret)])->assertOk();

    web('GET', 'auth/me')->assertOk();
});

it('gives full access again when the role is removed', function () {
    $person = account(Role::Patient);
    cookie_session($person);
    grant_role($person, Role::ClinicManager);
    web('GET', 'auth/me')->assertStatus(401);

    app(AssignsRoles::class)->revoke($person->fresh(), Role::ClinicManager);

    web('GET', 'auth/me')->assertOk();
});

it('refuses a browser session that never used the code, although two-step sign-in was set up elsewhere', function () {
    $person = account(Role::Patient);
    cookie_session($person);
    $secret = enroll_elsewhere($person);
    web('GET', 'auth/me')->assertOk(); // no role needs it yet

    grant_role($person, Role::ClinicManager);
    web('GET', 'auth/me')->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');

    // Not locked out: sign out, then sign in with the code.
    web('POST', 'auth/logout')->assertOk();
    web_sign_in_with_code($person, $secret);
    web('GET', 'auth/me')->assertOk();
});

it('keeps a browser session that signed in with the code when a role is granted', function () {
    $person = account(Role::Patient);
    $secret = enroll_elsewhere($person);
    web_sign_in_with_code($person, $secret);

    grant_role($person, Role::ClinicManager);

    web('GET', 'auth/me')->assertOk();
});

it('does not pass one account\'s code on to the next sign-in in the same browser', function () {
    $first = account(Role::Patient);
    web_sign_in_with_code($first, enroll_elsewhere($first));
    $second = account(Role::Patient);
    web('POST', 'auth/login', ['identifier' => $second->email, 'password' => TEST_PASSWORD])->assertOk();
    enroll_elsewhere($second);

    grant_role($second, Role::ClinicManager);

    web('GET', 'auth/me')->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
});

it('costs a patient no extra query once the roles are read, and a manager one', function () {
    $queries = function (Role $role): int {
        $person = account($role);
        if ($role === Role::ClinicManager) {
            web_sign_in_with_code($person, enroll_elsewhere($person));
        } else {
            cookie_session($person);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        web('GET', 'auth/me')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $patient = $queries(Role::Patient);
    web('POST', 'auth/logout')->assertOk();

    expect($queries(Role::ClinicManager) - $patient)->toBe(1);
});

it('answers a renewal after a manager role is granted with setup required and no refresh token (review-book2 B-1)', function () {
    config(['authentication.mfa.setup_url' => 'https://console.test/two-step']);
    $person = account(Role::Patient);
    $tokens = native_login($person)->assertOk()->json('data.tokens');
    grant_role($person, Role::ClinicManager);
    app('auth')->forgetGuards();

    $data = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $tokens['refresh_token']])->assertOk()->json('data');

    expect($data['mfa'])->toBe(['setup_required' => true, 'setup_url' => 'https://console.test/two-step'])
        ->and($data['tokens']['refresh_token'])->toBeNull()
        ->and($data['tokens']['access_token'])->not->toBeNull();
});
