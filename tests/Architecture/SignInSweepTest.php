<?php

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route;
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
        'POST api/v1/auth/account/deletion-status' => 'A deleted account cannot sign in; it proves itself with a code.',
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
