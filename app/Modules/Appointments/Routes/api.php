<?php

use App\Modules\Appointments\Http\Controllers\AppointmentsController;
use Illuminate\Support\Facades\Route;

/* Appointments module routes, under /api/v1 (api-specification.md §2.8). */

Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->prefix('appointments')->group(function () {
    Route::get('/', [AppointmentsController::class, 'index'])->middleware('throttle:appointment-read');
    Route::get('{id}', [AppointmentsController::class, 'show'])->whereUuid('id')->middleware('throttle:appointment-read');
    Route::post('/', [AppointmentsController::class, 'store'])->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/cancel', [AppointmentsController::class, 'cancel'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/reschedule', [AppointmentsController::class, 'reschedule'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/reschedule-proposals', [AppointmentsController::class, 'propose'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    foreach (['accept' => 'acceptProposal', 'decline' => 'declineProposal', 'withdraw' => 'withdrawProposal'] as $answer => $method) {
        Route::post("{id}/reschedule-proposals/{proposalId}/{$answer}", [AppointmentsController::class, $method])->whereUuid(['id', 'proposalId'])->middleware(['throttle:appointment-write', 'idempotent']);
    }
    Route::post('{id}/check-in', [AppointmentsController::class, 'checkIn'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/complete', [AppointmentsController::class, 'complete'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/no-show', [AppointmentsController::class, 'noShow'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
});
