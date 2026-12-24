<?php

use App\Modules\Authentication\Http\Middleware\EnsureMfaSatisfied;
use App\Modules\Authentication\Http\Middleware\EnsureSignInIsValid;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/*
 * T7: every route needs sign-in unless it is listed here with its reason. A new route without `auth` fails this test; add it to the
 * list only when anyone on the internet may call it.
 */

uses(TestCase::class);

/** @return array<string, string> "METHOD uri" => why it is public */
function public_routes(): array
{
    $directory = 'Public directory: verified, listed records only, no patient data.';
    $signIn = 'Used before sign-in; strictly throttled.';

    return [
        'GET /' => 'Root page, no data.',
        'GET sanctum/csrf-cookie' => 'A browser needs the CSRF cookie before it can sign in.',
        'GET docs/api' => 'API docs; refused outside the local environment (RestrictedDocsAccess).',
        'GET docs/api.json' => 'API docs; refused outside the local environment (RestrictedDocsAccess).',
        'GET storage/{path}' => 'Framework file route of the local disk; checks a signed URL itself.',
        'PUT storage/{path}' => 'Framework upload route of the local disk; checks a signed URL itself.',
        'GET api/v1/health' => 'Liveness probe, no data.',
        'GET api/v1/ready' => 'Readiness probe, component states only.',
        'POST api/v1/auth/register' => $signIn,
        'POST api/v1/auth/login' => $signIn,
        'POST api/v1/auth/otp' => $signIn,
        'POST api/v1/auth/otp/verify' => $signIn,
        'POST api/v1/auth/forgot-password' => $signIn,
        'POST api/v1/auth/reset-password' => $signIn,
        'POST api/v1/auth/mfa/verify' => $signIn,
        'POST api/v1/auth/refresh' => 'The refresh token is the credential.',
        'POST api/v1/auth/account/deletion-status' => 'A deleted account cannot sign in; it proves itself with the random receipt it was given.',
        'POST api/v1/payments/webhooks/{provider}' => 'Called by the payment provider; the signature is the credential.',
        'GET api/v1/doctors/credentials/{credentialId}/file' => 'Signed, expiring download URL (ValidateSignature).',
        'GET api/v1/doctors' => $directory,
        'GET api/v1/doctors/{doctorId}' => $directory,
        'GET api/v1/doctors/{doctorId}/services' => $directory,
        'GET api/v1/doctors/{doctorId}/schedules' => $directory,
        'GET api/v1/doctors/{doctorId}/availability' => $directory,
        'GET api/v1/doctors/{doctorId}/accepted-hmos' => $directory,
        'GET api/v1/availability' => $directory,
        'GET api/v1/clinics' => $directory,
        'GET api/v1/clinics/{clinicId}' => $directory,
        'GET api/v1/clinics/{clinicId}/doctors' => $directory,
        'GET api/v1/clinics/{clinicId}/operating-hours' => $directory,
        'GET api/v1/clinics/{clinicId}/accredited-hmos' => $directory,
        'GET api/v1/specialties' => $directory,
        'GET api/v1/search/doctors' => $directory,
        'GET api/v1/search/clinics' => $directory,
        'GET api/v1/search/hmos' => $directory,
        'GET api/v1/search/specialties' => $directory,
        'GET api/v1/presence/doctors/{doctorId}' => 'Public presence status of a listed doctor.',
    ];
}

it('needs sign-in on every route that is not listed as public', function () {
    $router = app('router');
    $open = [];
    foreach ($router->getRoutes() as $route) {
        /** @var Route $route */
        $signedIn = collect($router->gatherRouteMiddleware($route))->contains(fn ($m) => is_string($m) && str_starts_with($m, Authenticate::class));
        if (! $signedIn && $route->uri() !== '_scramble/dev-tools/devtools.js') { // registered by the dev-only docs package
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $open[] = "{$method} {$route->uri()}";
            }
        }
    }

    // Both ways: an unlisted open route fails, and so does a listed one that is gone or now needs sign-in.
    expect(array_values(array_diff($open, array_keys(public_routes()))))->toBe([])
        ->and(array_values(array_diff(array_keys(public_routes()), $open)))->toBe([]);
});

/** @return array<string, string> signed-in routes that may skip a session check => why */
function partial_session_routes(): array
{
    return [
        'POST api/v1/auth/logout' => 'Signing out must work before the second step is done.',
        'POST api/v1/auth/mfa/totp/setup' => 'A privileged account without two-step sign-in sets it up here; needs the current password.',
        'POST api/v1/auth/mfa/totp/confirm' => 'Finishes that set-up with a code from the new authenticator.',
    ];
}

/** @return list<string> signed-in routes that lack `signin.valid` or `mfa.satisfied` */
function routes_missing_session_checks(): array
{
    $router = app('router');
    $missing = [];
    foreach ($router->getRoutes() as $route) {
        /** @var Route $route */
        $middleware = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
        $signedIn = array_any($middleware, fn (string $m) => str_starts_with($m, Authenticate::class));
        if ($signedIn && array_diff([EnsureSignInIsValid::class, EnsureMfaSatisfied::class], $middleware) !== []) {
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $missing[] = "{$method} {$route->uri()}";
            }
        }
    }

    return $missing;
}

it('checks the session and the two-step sign-in on every signed-in route that is not listed as an exception', function () {
    $missing = routes_missing_session_checks();

    expect(array_values(array_diff($missing, array_keys(partial_session_routes()))))->toBe([])
        ->and(array_values(array_diff(array_keys(partial_session_routes()), $missing)))->toBe([]);
});

it('flags a signed-in route that skips the session or two-step check', function () {
    Router::middleware(['auth:sanctum', 'signin.valid'])->get('api/v1/fake/no-mfa', fn () => 'x');
    Router::middleware(['auth:sanctum', 'mfa.satisfied'])->get('api/v1/fake/no-signin-valid', fn () => 'x');
    Router::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->get('api/v1/fake/complete', fn () => 'x');

    expect(routes_missing_session_checks())->toContain('GET api/v1/fake/no-mfa', 'GET api/v1/fake/no-signin-valid');
});
