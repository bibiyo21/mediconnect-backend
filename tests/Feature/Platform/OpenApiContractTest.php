<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
 * The committed openapi/openapi.json is the API contract (C-4, D-33):
 * mediconnect-shared generates the API client from it. This fails whenever a
 * route, Form Request or response changes without the contract being
 * regenerated:  docker compose run --rm api php artisan scramble:export
 */

it('keeps the committed OpenAPI contract in sync with the code', function () {
    $fresh = storage_path('framework/testing/openapi.json');
    @mkdir(dirname($fresh), 0775, true);

    Artisan::call('scramble:export', ['--path' => $fresh]);

    $committed = base_path('openapi/openapi.json');
    expect(file_exists($committed))->toBeTrue('openapi/openapi.json is missing: run php artisan scramble:export');

    expect(json_decode((string) file_get_contents($fresh), true))
        ->toEqual(json_decode((string) file_get_contents($committed), true), 'openapi/openapi.json is stale: run php artisan scramble:export and commit it');
});

it('publishes an environment-independent contract with the auth schemes', function () {
    $doc = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);

    expect($doc['servers'])->toBe([['url' => '/api/v1']])
        ->and(array_keys($doc['components']['securitySchemes']))->toBe(['bearer', 'session'])
        ->and($doc['paths'])->toHaveKeys(['/auth/login', '/auth/register', '/auth/refresh', '/health']);
});

it('lists the Idempotency-Key header on every route behind the idempotent middleware', function () {
    $paths = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true)['paths'];
    $missing = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('idempotent', $route->gatherMiddleware(), true)) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operation = $paths[substr($route->uri(), 6)][strtolower($method)] ?? [];
            if (! in_array('Idempotency-Key', array_column($operation['parameters'] ?? [], 'name'), true)) {
                $missing[] = $method.' '.$route->uri();
            }
        }
    }

    expect($missing)->toBe([]);
});

it('names every reason a payment start is refused with in the contract (review book13b N-2)', function () {
    $text = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true)['paths']['/payments']['post']['responses']['409']['description'];

    foreach (['not_awaiting_payment', 'hold_expired', 'approval_time_passed', 'payment_in_progress', 'payment_under_review'] as $reason) {
        expect($text)->toContain($reason);
    }
});
