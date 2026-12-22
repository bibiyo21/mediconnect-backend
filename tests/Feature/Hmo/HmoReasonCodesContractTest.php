<?php

use App\Shared\OpenApi\DocumentsErrorEnvelope;
use Illuminate\Support\Facades\File;

/* The published contract names every refusal the HMO and accreditation modules can send (gate review m-8, m-9). */

it('lists every HMO reason_code in the ErrorEnvelope enum', function () {
    $allowed = (new ReflectionClassConstant(DocumentsErrorEnvelope::class, 'REASON_CODES'))->getValue();
    $sent = [];
    foreach (['Hmo', 'Accreditation'] as $module) {
        foreach (File::allFiles(app_path("Modules/{$module}")) as $file) {
            // new HmoRefused('code'), new self('code'), ::field('field', 'code') and CoverageChecksService::refused('code').
            preg_match_all('/(?:new HmoRefused\(|new self\(|refused\(|::field\(\s*(?:\'[a-z_]+\'|\$\w+),)\s*\'([a-z_]+)\'/', File::get($file->getPathname()), $found);
            foreach ($found[1] as $code) {
                $sent[$code] = $file->getFilename();
            }
        }
    }

    expect(count($sent))->toBeGreaterThan(50)
        ->and(array_diff_key($sent, array_flip($allowed)))->toBe([]);
});

it('documents 403 on every permission-guarded HMO operation, 409 on every write and 404 on every write to one record', function () {
    $paths = json_decode(File::get(base_path('openapi/openapi.json')), true)['paths'];
    $checked = 0;
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (! collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'hmo.permission:'))) {
            continue;
        }
        $method = strtolower($route->methods()[0]);
        $path = '/'.str_replace('api/v1/', '', $route->uri());
        $responses = array_map('strval', array_keys($paths[$path][$method]['responses']));
        $write = $method !== 'get' && $path !== '/hmos/match';
        $expected = ['403', ...($write ? ['409'] : []), ...($write && str_contains($path, '{') ? ['404'] : [])];
        expect(array_values(array_diff($expected, $responses)))->toBe([], strtoupper($method)." {$path}");
        $checked++;
    }
    expect($checked)->toBeGreaterThan(40)
        ->and(array_map('strval', array_keys($paths['/hmos/submissions']['post']['responses'])))->toContain('200', '201');
});

it('documents the other answers the HMO rules add: 503 on an import, 422 reasons on a walk-in and a merge, and no hmo_merged on a rejection', function () {
    $paths = json_decode(File::get(base_path('openapi/openapi.json')), true)['paths'];

    expect($paths['/admin/hmos/imports']['post']['responses']['503']['description'])->toContain('scanner_unavailable')
        ->and($paths['/walk-ins']['post']['responses']['422']['description'])->toContain('hmo_not_on_register', 'membership_not_valid_on_date')
        ->and($paths['/admin/hmos/{id}/merge']['post']['responses']['422']['description'])->toContain('destination_not_on_register')
        ->and($paths['/admin/hmo-reviews/acceptances/{id}/reject']['post']['responses']['409']['description'])->not->toContain('hmo_merged');
});
