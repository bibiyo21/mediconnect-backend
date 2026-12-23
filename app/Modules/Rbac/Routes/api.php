<?php

use App\Modules\Rbac\Http\Controllers\RoleGrantRequestsController;
use App\Modules\Rbac\Http\Controllers\StaffMfaResetController;
use Illuminate\Support\Facades\Route;

/*
 * Two-person grant of FINANCE_OFFICER (HAG-87), under /api/v1/admin/role-grant-requests (api-specification.md §2.15). The gate needs an active
 * SUPER_ADMIN holding roles.manage. Every change needs a fresh step-up, and `step-up` runs before `idempotent` so a replay is judged again.
 * Who may decide a given request (not the requester, not the grantee) and the expiry are enforced under lock in RoleGrantRequests.
 */
Route::prefix('admin/role-grant-requests')->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    Route::get('/', [RoleGrantRequestsController::class, 'index'])->middleware(['can:manage-role-grants', 'throttle:role-grant-read']);
    Route::get('{id}', [RoleGrantRequestsController::class, 'show'])->whereUuid('id')->middleware(['can:manage-role-grants', 'throttle:role-grant-read']);
    Route::post('/', [RoleGrantRequestsController::class, 'store'])->middleware(['can:manage-role-grants', 'step-up', 'throttle:role-grant-write', 'idempotent']);
    foreach (['approve', 'reject', 'cancel'] as $action) {
        Route::post("{id}/{$action}", [RoleGrantRequestsController::class, $action])->whereUuid('id')->middleware(['can:manage-role-grants', 'step-up', 'throttle:role-grant-write', 'idempotent']);
    }
});

// 6P-4: staff two-step reset. Permission and step-up run before `idempotent`, so a replay is judged again.
Route::post('admin/users/{userId}/mfa-reset', StaffMfaResetController::class)->whereUuid('userId')
    ->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:reset-staff-mfa', 'step-up', 'throttle:role-grant-write', 'idempotent']);
