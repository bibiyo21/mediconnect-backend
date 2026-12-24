<?php

use App\Modules\Authentication\Contracts\ResetsMfa;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The phone half of review-book2 B-3: with a role that needs two-step sign-in, a token sign-in keeps full access at renewal only if
 * that sign-in itself gave the second factor. `user_devices` has one row per sign-in and holds the answer.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
    config(['authentication.mfa.setup_url' => 'https://console.test/two-step']);
});

/** A request with these tokens, the user read again as a new request would. */
function phone(string $method, string $uri, array $tokens, array $data = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$uri, $data, bearer($tokens['access_token']));
}

function renew(array $tokens): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $tokens['refresh_token']]);
}

/** A renewal that keeps full access; returns the new tokens. */
function renew_full(array $tokens): array
{
    $data = renew($tokens)->assertOk()->assertJsonPath('data.mfa.setup_required', false)->json('data.tokens');
    expect($data['refresh_token'])->not->toBeNull();
    phone('GET', 'auth/me', $data)->assertOk();

    return $data;
}

/**
 * A renewal of an enrolled account that must sign in again. `setup_required` is false on purpose: the app then ends the session
 * (no refresh token) and never tells an enrolled person to set two-step sign-in up.
 */
function renew_refused_full(array $tokens): array
{
    $data = renew($tokens)->assertOk()->json('data');
    expect($data['mfa'])->toBe(['setup_required' => false, 'setup_url' => null])
        ->and($data['tokens']['refresh_token'])->toBeNull()
        ->and($data['tokens']['refresh_token_expires_at'])->toBeNull();
    phone('GET', 'auth/me', $data['tokens'])->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');

    return $data['tokens'];
}

function phone_sign_in(User $user): array
{
    app('auth')->forgetGuards();

    return native_login($user)->assertOk()->json('data.tokens');
}

/** Password then code, on a phone. */
function phone_sign_in_with_code(User $user, string $secret): array
{
    test()->travel(31)->seconds();
    app('auth')->forgetGuards();
    $challenge = native_login($user)->assertOk()->json('data.mfa_challenge_id');

    return test()->postJson('/api/v1/auth/mfa/verify', ['mfa_challenge_id' => $challenge, 'code' => current_totp($secret)])->assertOk()->json('data.tokens');
}

/** Sets two-step sign-in up on the signed-in phone; returns [secret, new tokens]. */
function phone_set_up(array $tokens): array
{
    $secret = phone('POST', 'auth/mfa/totp/setup', $tokens, ['current_password' => TEST_PASSWORD])->assertOk()->json('data.secret');
    $new = phone('POST', 'auth/mfa/totp/confirm', $tokens, ['code' => current_totp($secret)])->assertOk()->json('data.tokens');

    return [$secret, $new];
}

it('asks an older phone to sign in again when two-step sign-in was set up elsewhere and a role is granted', function () {
    $person = account(Role::Patient);
    $tokens = phone_sign_in($person);
    $secret = enroll_elsewhere($person);
    grant_role($person, Role::ClinicManager);

    renew_refused_full($tokens);

    renew_full(phone_sign_in_with_code($person, $secret));
});

it('keeps a phone that set two-step sign-in up itself, before the role was granted', function () {
    $person = account(Role::Patient);
    [, $tokens] = phone_set_up(phone_sign_in($person));
    grant_role($person, Role::ClinicManager);

    renew_full(renew_full($tokens));
});

it('keeps a phone that sets two-step sign-in up after the role was granted', function () {
    $person = account(Role::Patient);
    $old = phone_sign_in($person);
    grant_role($person, Role::ClinicManager);

    [, $tokens] = phone_set_up($old);

    renew_full($tokens);
    renew($old)->assertStatus(401); // the refresh token from before the code is dead
});

it('keeps a phone that signed in with the code before the role was granted', function () {
    $person = account(Role::Patient);
    $tokens = phone_sign_in_with_code($person, enroll_elsewhere($person));
    grant_role($person, Role::ClinicManager);

    renew_full(renew_full($tokens));
});

it('changes nothing for a role that does not need two-step sign-in', function (Role $role) {
    $person = account($role);
    $tokens = phone_sign_in($person);
    enroll_elsewhere($person);

    renew_full($tokens);
})->with([Role::Patient, Role::Doctor, Role::ClinicStaff]);

it('keeps full access when the role is removed before the phone renews', function () {
    $person = account(Role::Patient);
    $tokens = phone_sign_in($person);
    enroll_elsewhere($person);
    grant_role($person, Role::ClinicManager);
    app(AssignsRoles::class)->revoke($person->fresh(), Role::ClinicManager);

    renew_full($tokens);
});

it('does not carry the second factor over to a new sign-in', function () {
    $person = account(Role::Patient);
    $first = phone_sign_in_with_code($person, enroll_elsewhere($person));
    app(ResetsMfa::class)->reset($person->fresh());
    renew($first)->assertStatus(401);

    $second = phone_sign_in($person); // a reset owes a new setup: limited, nothing to renew

    expect($second['refresh_token'])->toBeNull()
        ->and(DB::table('user_devices')->where('user_id', $person->id)->orderBy('id')->pluck('mfa_verified_at')->map(fn ($at) => $at !== null)->all())
        ->toBe([true, false]);
});

it('asks a phone whose sign-in has no record to sign in once more, only with a role that needs it', function () {
    $patient = account(Role::Patient);
    $manager = account(Role::Patient);
    $patientTokens = phone_sign_in_with_code($patient, enroll_elsewhere($patient));
    $managerTokens = phone_sign_in_with_code($manager, enroll_elsewhere($manager));
    grant_role($manager, Role::ClinicManager);
    DB::table('user_devices')->update(['mfa_verified_at' => null]); // a row from before the column

    renew_full($patientTokens);
    renew_refused_full($managerTokens);
});

it('still ends the family when a refresh token is used again after a limited renewal', function () {
    $person = account(Role::Patient);
    $tokens = phone_sign_in($person);
    enroll_elsewhere($person);
    grant_role($person, Role::ClinicManager);
    $limited = renew_refused_full($tokens);

    renew($tokens)->assertStatus(401);

    phone('POST', 'auth/logout', $limited)->assertStatus(401);
    expect(DB::table('auth_refresh_tokens')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('security_events')->where('event_type', 'REFRESH_TOKEN_REUSE')->count())->toBe(1);
});

it('never gives a second phone the proof of the one that set two-step sign-in up', function () {
    $person = account(Role::Patient);
    $other = phone_sign_in($person);
    $mine = phone_sign_in($person);
    grant_role($person, Role::ClinicManager);
    [, $tokens] = phone_set_up($mine);

    renew_refused_full($other);
    renew_full($tokens);
});
