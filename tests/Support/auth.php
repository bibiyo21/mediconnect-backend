<?php

use App\Modules\Authentication\Services\MfaService;
use App\Modules\Notifications\Contracts\SendsOneTimeMessages;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeOneTimeMessages;

const TEST_PASSWORD = 'Correct-horse-42';
const WEB_ORIGIN = 'http://localhost:3000';

function fake_messages(): FakeOneTimeMessages
{
    $fake = new FakeOneTimeMessages;
    app()->instance(SendsOneTimeMessages::class, $fake);

    return $fake;
}

function seed_roles(): void
{
    test()->seed(RbacSeeder::class);
}

function account(Role ...$roles): User
{
    $user = User::factory()->create(['password' => TEST_PASSWORD]);
    foreach ($roles as $role) {
        app(RoleAssignment::class)->assignApproved($user, $role); // test set-up: gated roles (SUPER_ADMIN, FINANCE_OFFICER) without the two-person flow
    }

    return $user->refresh();
}

/** Native (token) login. */
function native_login(User $user, string $platform = 'IOS'): TestResponse
{
    return test()->postJson('/api/v1/auth/login', [
        'identifier' => $user->email,
        'password' => TEST_PASSWORD,
        'device' => ['platform' => $platform, 'name' => 'Test phone'],
    ]);
}

/** A browser (cookie) sign-in: send the returned Origin with each request. */
function cookie_session(User $user, string $password = TEST_PASSWORD): array
{
    app('auth')->forgetGuards();
    test()->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => $password], ['Origin' => WEB_ORIGIN])
        ->assertOk()->assertJsonMissingPath('data.tokens');
    app('auth')->forgetGuards();

    return ['Origin' => WEB_ORIGIN];
}

function bearer(string $token): array
{
    return ['Authorization' => 'Bearer '.$token];
}

function current_totp(string $secret, int $offsetSteps = 0): string
{
    $g = new Google2FA;

    // Same clock as the server (Carbon, so Laravel's travel() applies).
    return $g->oathTotp($secret, intdiv(now()->getTimestamp(), $g->getKeyRegeneration()) + $offsetSteps);
}

/** Enrolls MFA for a privileged user; returns [secret, recovery codes, full access token]. */
function enroll_mfa(User $user): array
{
    $limited = native_login($user)->json('data.tokens.access_token');
    app('auth')->forgetGuards(); // the login request can leave an earlier test user cached on the guard
    $secret = test()->postJson('/api/v1/auth/mfa/totp/setup', ['current_password' => TEST_PASSWORD], bearer($limited))->assertOk()->json('data.secret');
    $confirm = test()->postJson('/api/v1/auth/mfa/totp/confirm', ['code' => current_totp($secret)], bearer($limited))->assertOk()->json('data');
    app('auth')->forgetGuards();

    return [$secret, $confirm['recovery_codes'], $confirm['tokens']['access_token']];
}

function grant_role(User $user, Role $role): void
{
    app(AssignsRoles::class)->assign($user->fresh(), $role);
}

/** Two-step sign-in turned on from another device: nothing in the session or token under test changes. */
function enroll_elsewhere(User $user): string
{
    $mfa = app(MfaService::class);
    $secret = $mfa->startEnrollment($user)['secret'];
    $mfa->confirmEnrollment($user, current_totp($secret));

    return $secret;
}

/**
 * Signs in a privileged user with MFA. With $stepUp the token also carries a
 * fresh step-up (needed for suspend, roles and settings).
 *
 * @return array{0: User, 1: array<string, string>, 2: string}
 */
function admin_session(Role $role = Role::Admin, bool $stepUp = true): array
{
    app('auth')->forgetGuards(); // the test client caches the previous user between requests
    $admin = account($role);
    [$secret, , $access] = enroll_mfa($admin);
    if ($stepUp) {
        test()->travel(31)->seconds();
        test()->postJson('/api/v1/auth/mfa/step-up', ['code' => current_totp($secret)], bearer($access))->assertOk();
        app('auth')->forgetGuards();
    }

    return [$admin, bearer($access), $secret];
}

/** A patient account as registration creates it: user, user profile and patient profile. */
function patient_account(): User
{
    $user = account(Role::Patient);
    $user->profile()->create(['first_name' => 'Ana', 'last_name' => 'Santos', 'date_of_birth' => '1990-05-01']);
    PatientProfile::factory()->create([
        'user_id' => $user->id, 'first_name' => 'Ana', 'last_name' => 'Santos', 'date_of_birth' => '1990-05-01',
    ]);

    return $user->refresh();
}

/** Signs a user in natively and returns bearer headers. */
function signed_in(User $user): array
{
    return bearer(native_login($user)->assertOk()->json('data.tokens.access_token'));
}

/** A live refresh token on a hand-made device: a push goes only to a device that is still signed in. */
function sign_in_device(string $deviceId): void
{
    DB::table('auth_refresh_tokens')->insert([
        'id' => (string) Str::uuid7(), 'user_device_id' => $deviceId, 'token_hash' => hash('sha256', Str::random(40)),
        'family_id' => (string) Str::uuid7(), 'expires_at' => now()->addDay(), 'created_at' => now(),
    ]);
}
