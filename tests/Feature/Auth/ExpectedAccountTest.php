<?php

use App\Shared\Http\Middleware\EnsureExpectedAccount;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * X-Account-Id (review 6W-7 M-1): windows share one session cookie, so a window that still shows account A must not save A's form into
 * B's record. The header is a safety check only.
 */

beforeEach(function () {
    seed_roles();
    fake_messages();
    $this->ben = patient_account();
    $this->ana = patient_account();
});

/** @return array<string, mixed> */
function child_form(): array
{
    return ['first_name' => 'Mia', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD', 'guardian_attestation' => true,
        'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')];
}

it('refuses a write meant for another account, before anything is stored, for tokens and cookie sessions', function (string $how) {
    $headers = $how === 'bearer' ? bearer(native_login($this->ben)->json('data.tokens.access_token')) : cookie_session($this->ben);
    app('auth')->forgetGuards();
    $before = [DB::table('dependents')->count(), DB::table('patient_profiles')->count(), DB::table('idempotency_keys')->count()];

    $this->postJson('/api/v1/patients/me/dependents', child_form(), [...$headers, 'X-Account-Id' => $this->ana->id, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_CHANGED');

    expect([DB::table('dependents')->count(), DB::table('patient_profiles')->count(), DB::table('idempotency_keys')->count()])->toBe($before);
})->with(['bearer', 'cookie']);

it('judges the header before validation, so nothing about the form is answered', function () {
    $headers = session_for($this->ben);

    $this->patchJson('/api/v1/patients/me', ['date_of_birth' => 'not a date'], [...$headers, 'X-Account-Id' => $this->ana->id])
        ->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_CHANGED');
});

it('does not refresh the sign-in heartbeat of the refused request', function () {
    $headers = session_for($this->ben);
    DB::table('user_devices')->update(['last_seen_at' => now()->subHour()]);
    $before = DB::table('user_devices')->orderBy('id')->pluck('last_seen_at')->all();
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/auth/me', [...$headers, 'X-Account-Id' => $this->ana->id])->assertStatus(409);

    expect(DB::table('user_devices')->orderBy('id')->pluck('last_seen_at')->all())->toBe($before);
});

it('changes nothing when the header is right, in either letter case, or absent', function (?string $case) {
    $headers = session_for($this->ben);
    $header = match ($case) {
        'same' => ['X-Account-Id' => $this->ben->id],
        'upper' => ['X-Account-Id' => strtoupper($this->ben->id)],
        default => [],
    };

    $this->getJson('/api/v1/auth/me', [...$headers, ...$header])->assertOk()->assertJsonPath('data.id', $this->ben->id);
})->with(['same', 'upper', null]);

it('refuses junk and an empty value as another account', function (string $value) {
    $headers = session_for($this->ben);

    $this->getJson('/api/v1/auth/me', [...$headers, 'X-Account-Id' => $value])->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_CHANGED');
})->with(['nonsense', '']);

it('is not a credential: without a sign-in it is still 401, and public routes ignore it', function () {
    fresh_session();
    $this->getJson('/api/v1/auth/me', ['X-Account-Id' => $this->ben->id])->assertUnauthorized();
    $this->getJson('/api/v1/specialties', ['X-Account-Id' => (string) Str::uuid7()])->assertOk();
});

it('lets the browser send it', function () {
    $this->call('OPTIONS', '/api/v1/auth/me', [], [], [], ['HTTP_ORIGIN' => 'http://localhost:3000', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-account-id'])->assertNoContent();

    expect(config('cors.allowed_headers'))->toContain('X-Account-Id');
});

it('is in the contract on signed-in operations only', function () {
    $contract = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);
    $names = fn (array $op) => array_column($op['parameters'] ?? [], 'name');

    expect($names($contract['paths']['/patients/me']['patch']))->toContain('X-Account-Id')
        ->and($contract['paths']['/patients/me']['patch']['responses'])->toHaveKey('409')
        ->and($names($contract['paths']['/auth/login']['post']))->not->toContain('X-Account-Id');
});

it('sits directly after sign-in on every route that needs one (review 6P-2 n-3)', function () {
    $router = app('router');
    $wrong = [];
    foreach ($router->getRoutes() as $route) {
        $middleware = array_values($router->gatherRouteMiddleware($route));
        foreach ($middleware as $i => $name) {
            if (is_string($name) && str_starts_with($name, Authenticate::class.':')
                && str_starts_with($route->uri(), 'api/') && ($middleware[$i + 1] ?? null) !== EnsureExpectedAccount::class) {
                $wrong[] = $route->uri();
            }
        }
    }

    expect($wrong)->toBe([]);
});
