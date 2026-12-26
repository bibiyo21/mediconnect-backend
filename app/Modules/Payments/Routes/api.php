<?php

use App\Modules\Payments\Http\Controllers\AdminClinicPaymentsController;
use App\Modules\Payments\Http\Controllers\AdminCommissionRulesController;
use App\Modules\Payments\Http\Controllers\AdminRefundsController;
use App\Modules\Payments\Http\Controllers\ClinicDiscountsController;
use App\Modules\Payments\Http\Controllers\ClinicPaymentsController;
use App\Modules\Payments\Http\Controllers\PaymentsController;
use App\Modules\Payments\Http\Controllers\PaymentWebhooksController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/* Payments module routes, under /api/v1 (api-specification.md §2.11, §4). */

// No user, session or CSRF: the provider's signature is the authentication.
Route::post('payments/webhooks/{provider}', [PaymentWebhooksController::class, 'store'])->where('provider', '[a-z0-9_]{1,20}')
    ->middleware('throttle:payment-webhooks')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);

Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    Route::post('payments', [PaymentsController::class, 'store'])->middleware(['throttle:payment-write', 'idempotent']);
    Route::post('payments/{id}/cancel', [PaymentsController::class, 'cancel'])->whereUuid('id')->middleware(['throttle:payment-write', 'idempotent']);
    Route::get('payments/latest', [PaymentsController::class, 'latest'])->middleware('throttle:payment-read');
    Route::get('payments/{id}', [PaymentsController::class, 'show'])->whereUuid('id')->middleware('throttle:payment-read');
    // 7C: the clinic's record of money taken at its desk. Membership and permission at the location are judged in the service.
    Route::post('appointments/{id}/clinic-payment', [ClinicPaymentsController::class, 'store'])->whereUuid('id')->middleware(['throttle:payment-write', 'idempotent']);
    // Booking fees increment 14: the discount the law gives, off what the visit owes at the clinic. Judged in the service.
    Route::post('appointments/{id}/lawful-discount', [ClinicDiscountsController::class, 'store'])->whereUuid('id')->middleware(['throttle:payment-write', 'idempotent']);
    Route::get('appointments/{id}/payment', [PaymentsController::class, 'forAppointment'])->whereUuid('id')->middleware('throttle:payment-read');
});

// Maker-checker on cancellation refunds (rbac-permissions.md §7): permission and step-up run before `idempotent`, so a replay is judged again.
Route::prefix('admin/refunds')->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:refunds.approve'])->group(function () {
    Route::get('/', [AdminRefundsController::class, 'index'])->middleware('throttle:payment-read');
    foreach (['approve', 'reject'] as $decision) {
        Route::post("{refundId}/{$decision}", [AdminRefundsController::class, $decision])->whereUuid('refundId')->middleware(['step-up', 'throttle:payment-write', 'idempotent']);
    }
    // D-10e and D-10f: one asks, a different one approves.
    Route::post('{refundId}/actions', [AdminRefundsController::class, 'requestAction'])->whereUuid('refundId')->middleware(['step-up', 'throttle:payment-write', 'idempotent']);
    Route::post('{refundId}/actions/{actionId}/approve', [AdminRefundsController::class, 'approveAction'])->whereUuid(['refundId', 'actionId'])->middleware(['step-up', 'throttle:payment-write', 'idempotent']);
    Route::post('{refundId}/actions/{actionId}/reject', [AdminRefundsController::class, 'rejectAction'])->whereUuid(['refundId', 'actionId'])->middleware(['step-up', 'throttle:payment-write', 'idempotent']);
    Route::get('{refundId}/actions/{actionId}/proof', [AdminRefundsController::class, 'proof'])->whereUuid(['refundId', 'actionId'])->middleware('throttle:payment-read');
});

// 7C-2: lists and balances. The service narrows to scope G or the caller's own clinic locations.
Route::prefix('admin/clinic-payments')->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:payments.view', 'throttle:payment-read'])->group(function () {
    Route::get('/', [AdminClinicPaymentsController::class, 'index']);
    Route::get('balances', [AdminClinicPaymentsController::class, 'balances']);
});

Route::post('admin/clinic-payments/{id}/void', [ClinicPaymentsController::class, 'void'])->whereUuid('id')
    ->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:payments.reconcile', 'step-up', 'throttle:payment-write', 'idempotent']);

Route::get('admin/clinic-discounts', [ClinicDiscountsController::class, 'index'])
    ->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:payments.view', 'throttle:payment-read']);
Route::post('admin/clinic-discounts/{id}/void', [ClinicDiscountsController::class, 'void'])->whereUuid('id')
    ->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:payments.reconcile', 'step-up', 'throttle:payment-write', 'idempotent']);

// Platform commission rate (D-21). Permission and step-up run before `idempotent`, so a replay is judged again. No maker-checker (owner decision).
Route::prefix('admin/commission-rules')->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:payments.commission.manage'])->group(function () {
    Route::get('/', [AdminCommissionRulesController::class, 'index'])->middleware('throttle:payment-read');
    Route::post('/', [AdminCommissionRulesController::class, 'store'])->middleware(['step-up', 'throttle:payment-write', 'idempotent']);
});
