<?php

use App\Modules\Appointments\Http\Controllers\AppointmentsController;
use App\Modules\Appointments\Http\Controllers\HoldTermsController;
use Illuminate\Support\Facades\Route;

/* Appointments module routes, under /api/v1 (api-specification.md §2.8). */

// Booking fees increment 5: the terms of a held time, under the hold's path; the terms are Appointments'.
Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'throttle:appointment-read'])
    ->get('availability/holds/{reservationId}/terms', HoldTermsController::class)->whereUuid('reservationId');

Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->prefix('appointments')->group(function () {
    Route::get('/', [AppointmentsController::class, 'index'])->middleware('throttle:appointment-read');
    // Its own limit: every page of the clinic console asks, and that must not use up the reads of the pages themselves.
    Route::get('awaiting-answer', [AppointmentsController::class, 'awaitingAnswer'])->middleware('throttle:appointment-awaiting');
    Route::get('{id}', [AppointmentsController::class, 'show'])->whereUuid('id')->middleware('throttle:appointment-read');
    Route::post('/', [AppointmentsController::class, 'store'])->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/cancel', [AppointmentsController::class, 'cancel'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/reschedule', [AppointmentsController::class, 'reschedule'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/reschedule-proposals', [AppointmentsController::class, 'propose'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    foreach (['accept' => 'acceptProposal', 'decline' => 'declineProposal', 'withdraw' => 'withdrawProposal'] as $answer => $method) {
        Route::post("{id}/reschedule-proposals/{proposalId}/{$answer}", [AppointmentsController::class, $method])->whereUuid(['id', 'proposalId'])->middleware(['throttle:appointment-write', 'idempotent']);
    }
    Route::post('{id}/approve', [AppointmentsController::class, 'approve'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/decline', [AppointmentsController::class, 'decline'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/fee-waiver', [AppointmentsController::class, 'waiveFee'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/check-in', [AppointmentsController::class, 'checkIn'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/complete', [AppointmentsController::class, 'complete'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
    Route::post('{id}/no-show', [AppointmentsController::class, 'noShow'])->whereUuid('id')->middleware(['throttle:appointment-write', 'idempotent']);
});
