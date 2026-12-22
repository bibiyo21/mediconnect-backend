<?php

use App\Modules\Payouts\Http\Controllers\AdminPayoutsController;
use App\Modules\Payouts\Http\Controllers\DoctorPayoutAccountController;
use App\Modules\Payouts\Http\Controllers\MyEarningsController;
use App\Modules\Payouts\Http\Middleware\EnsureVerifyTargetIsCurrent;
use Illuminate\Support\Facades\Route;

/*
 * Payouts module routes, under /api/v1 (api-specification.md §2.11). Permission and step-up run before `idempotent`, so a replay is judged
 * again; `verify` also checks the account id against the current account before that, so a replay never returns a stale answer. Maker-checker and the balance are enforced under lock in PayoutOperations; reads are narrowed to the caller's scope.
 */
Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    // The signed-in doctor's own money (6M-6), read only.
    Route::middleware(['can:payouts.view', 'throttle:payout-read'])->group(function () {
        Route::get('doctors/me/earnings', [MyEarningsController::class, 'show']);
        Route::get('doctors/me/payouts', [MyEarningsController::class, 'payouts']);
    });

    Route::prefix('admin/payouts')->group(function () {
        Route::get('/', [AdminPayoutsController::class, 'index'])->middleware(['can:payouts.view', 'throttle:payout-read']);
        Route::get('{id}', [AdminPayoutsController::class, 'show'])->whereUuid('id')->middleware(['can:payouts.view', 'throttle:payout-read']);
        Route::post('/', [AdminPayoutsController::class, 'store'])->middleware(['can:payouts.process', 'step-up', 'throttle:payout-write', 'idempotent']);
        foreach (['approve' => 'approve', 'mark-paid' => 'markPaid', 'cancel' => 'cancel'] as $path => $method) {
            Route::post("{id}/{$path}", [AdminPayoutsController::class, $method])->whereUuid('id')->middleware(['can:payouts.process', 'step-up', 'throttle:payout-write', 'idempotent']);
        }
    });

    Route::prefix('admin/doctors/{doctorProfileId}/payout-account')->whereUuid('doctorProfileId')->group(function () {
        Route::get('/', [DoctorPayoutAccountController::class, 'show'])->middleware(['can:payouts.view', 'throttle:payout-read']);
        Route::put('/', [DoctorPayoutAccountController::class, 'update'])->middleware(['can:payouts.process', 'step-up', 'throttle:payout-write', 'idempotent']);
        Route::post('verify', [DoctorPayoutAccountController::class, 'verify'])->middleware(['can:payouts.process', 'step-up', 'throttle:payout-write', EnsureVerifyTargetIsCurrent::class, 'idempotent']);
    });
});
