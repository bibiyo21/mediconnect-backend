<?php

use App\Modules\Hmo\Http\Controllers\AdminHmoDuplicatesController;
use App\Modules\Hmo\Http\Controllers\AdminHmoImportsController;
use App\Modules\Hmo\Http\Controllers\AdminHmoMergeController;
use App\Modules\Hmo\Http\Controllers\AdminHmoPlansController;
use App\Modules\Hmo\Http\Controllers\AdminHmosController;
use App\Modules\Hmo\Http\Controllers\AdminHmoSubmissionsController;
use App\Modules\Hmo\Http\Controllers\CoverageChecksController;
use App\Modules\Hmo\Http\Controllers\HmoController;
use App\Modules\Hmo\Http\Controllers\HmoMatchController;
use App\Modules\Hmo\Http\Controllers\HmoSubmissionsController;
use App\Modules\Hmo\Http\Controllers\MembershipsController;
use Illuminate\Support\Facades\Route;

/*
 * HMO directory, matching and review (api-specification.md §2.12 and §2.15), under /api/v1. `hmo.permission` is `can:` that also writes a
 * refusal to the audit log; the throttle runs before it. Directory writes are never automatic: matching only suggests, submissions wait for
 * an administrator, and a merge needs `hmos.merge`, a fresh step-up and an Idempotency-Key (`step-up` before `idempotent`, so a replay is judged again).
 */
Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    Route::get('patients/me/hmo-memberships', [MembershipsController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.submit']);
    Route::post('patients/me/hmo-memberships', [MembershipsController::class, 'store'])->middleware(['throttle:hmo-submit', 'hmo.permission:hmos.submit', 'idempotent']);
    Route::patch('patients/me/hmo-memberships/{id}', [MembershipsController::class, 'update'])->whereUuid('id')->middleware(['throttle:hmo-submit', 'hmo.permission:hmos.submit']);
    Route::delete('patients/me/hmo-memberships/{id}', [MembershipsController::class, 'destroy'])->whereUuid('id')->middleware(['throttle:hmo-submit', 'hmo.permission:hmos.submit']);

    Route::get('hmos', [HmoController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.view']);
    Route::get('hmos/{id}/plans', [HmoController::class, 'plans'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.view']);
    Route::post('hmos/match', HmoMatchController::class)->middleware(['throttle:hmo-match', 'hmo.permission:hmos.submit']);
    Route::get('hmos/submissions', [HmoSubmissionsController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.submit']);
    Route::post('hmos/submissions', [HmoSubmissionsController::class, 'store'])->middleware(['throttle:hmo-submit', 'hmo.permission:hmos.submit', 'idempotent']);
    // Coverage (7B-1): the clinic answers, the patient consents to pay when it could not be confirmed.
    Route::get('hmos/coverage-checks', [CoverageChecksController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.verify_coverage']);
    Route::patch('hmos/coverage-checks/{id}', [CoverageChecksController::class, 'update'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify_coverage', 'idempotent']);
    Route::post('hmos/coverage-checks/{id}/self-pay-consent', [CoverageChecksController::class, 'selfPayConsent'])->whereUuid('id')->middleware(['throttle:hmo-submit', 'idempotent']);
    Route::get('hmos/{id}', [HmoController::class, 'show'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.view']);

    Route::prefix('admin/hmos')->group(function () {
        Route::get('/', [AdminHmosController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.verify']);
        Route::post('/', [AdminHmosController::class, 'store'])->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);

        Route::get('submissions', [AdminHmoSubmissionsController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.verify']);
        foreach (['approve' => 'approve', 'resolve' => 'resolve', 'reject' => 'reject', 'request-info' => 'requestInfo'] as $path => $method) {
            Route::post("submissions/{id}/{$path}", [AdminHmoSubmissionsController::class, $method])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);
        }

        Route::get('duplicates', [AdminHmoDuplicatesController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.review_duplicates']);
        Route::post('duplicates/{id}/classify', [AdminHmoDuplicatesController::class, 'classify'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.review_duplicates', 'idempotent']);

        // Official register import (`hmos.import`): upload stages a diff, a person decides every change, apply needs a fresh step-up.
        Route::prefix('imports')->group(function () {
            Route::get('/', [AdminHmoImportsController::class, 'index'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.import']);
            Route::post('/', [AdminHmoImportsController::class, 'store'])->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.import']);
            Route::get('{id}', [AdminHmoImportsController::class, 'show'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.import']);
            Route::get('{id}/records', [AdminHmoImportsController::class, 'records'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.import']);
            // One decision per row, so the higher read limit: a register has more rows than the write limit allows in a minute.
            Route::post('{id}/records/{recordId}/decision', [AdminHmoImportsController::class, 'decide'])->whereUuid(['id', 'recordId'])->middleware(['throttle:hmo-read', 'hmo.permission:hmos.import', 'idempotent']);
            Route::post('{id}/apply', [AdminHmoImportsController::class, 'apply'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.import', 'step-up', 'idempotent']);
            Route::post('{id}/abandon', [AdminHmoImportsController::class, 'abandon'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.import', 'idempotent']);
        });

        Route::get('{id}/plans', [AdminHmoPlansController::class, 'index'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.verify']);
        Route::post('{id}/plans', [AdminHmoPlansController::class, 'store'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);
        Route::patch('{id}/plans/{planId}', [AdminHmoPlansController::class, 'update'])->whereUuid(['id', 'planId'])->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);
        Route::post('{id}/plans/{planId}/benefits', [AdminHmoPlansController::class, 'addBenefit'])->whereUuid(['id', 'planId'])->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);
        Route::delete('{id}/plans/{planId}/benefits/{benefitId}', [AdminHmoPlansController::class, 'removeBenefit'])->whereUuid(['id', 'planId', 'benefitId'])->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify']);
        Route::get('{id}', [AdminHmosController::class, 'show'])->whereUuid('id')->middleware(['throttle:hmo-read', 'hmo.permission:hmos.verify']);
        Route::patch('{id}', [AdminHmosController::class, 'update'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.verify', 'idempotent']);
        Route::post('{id}/aliases', [AdminHmosController::class, 'addAlias'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.manage_aliases', 'idempotent']);
        Route::post('{id}/merge', AdminHmoMergeController::class)->whereUuid('id')->middleware(['throttle:hmo-admin-write', 'hmo.permission:hmos.merge', 'step-up', 'idempotent']);
    });
});
