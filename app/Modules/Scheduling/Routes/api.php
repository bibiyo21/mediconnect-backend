<?php

use App\Modules\Scheduling\Http\Controllers\AvailabilityController;
use App\Modules\Scheduling\Http\Controllers\ClinicBookingPoliciesController;
use App\Modules\Scheduling\Http\Controllers\ClinicServiceModesController;
use App\Modules\Scheduling\Http\Controllers\HoldsController;
use App\Modules\Scheduling\Http\Controllers\MyServiceModesController;
use App\Modules\Scheduling\Http\Controllers\PublicSchedulesController;
use App\Modules\Scheduling\Http\Controllers\ScheduleExceptionsController;
use App\Modules\Scheduling\Http\Controllers\SchedulesController;
use Illuminate\Support\Facades\Route;

/* Scheduling module routes, under /api/v1 (api-specification.md scheduling rows). */

// Public weekly summary (4.3): hours only, ACTIVE doctors only.
Route::middleware('throttle:120,1')->group(function () {
    Route::get('doctors/{doctorId}/schedules', PublicSchedulesController::class)->whereUuid('doctorId');
    // Availability (4.6): the projection, advisory (§11.6). 120 a minute per IP (Phase 4 plan Q11).
    Route::get('doctors/{doctorId}/availability', [AvailabilityController::class, 'doctor'])->whereUuid('doctorId');
    Route::get('availability', [AvailabilityController::class, 'many']);
});

Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    // Service modes (4.2): the doctor's own, and a clinic's for its locations.
    Route::get('doctors/me/service-modes', [MyServiceModesController::class, 'index']);
    Route::put('doctors/me/services/{serviceId}/mode', [MyServiceModesController::class, 'update'])->whereUuid('serviceId');
    Route::get('clinics/{clinicId}/service-modes', [ClinicServiceModesController::class, 'index'])->whereUuid('clinicId');
    Route::put('clinics/{clinicId}/services/{serviceId}/mode', [ClinicServiceModesController::class, 'update'])->whereUuid(['clinicId', 'serviceId']);

    // Booking settings of a clinic (booking fees increment 4): its manager only; every write is a new version.
    Route::get('clinics/{clinicId}/booking-policies', [ClinicBookingPoliciesController::class, 'index'])->whereUuid('clinicId')->middleware('throttle:booking-policy-read');
    Route::get('clinics/{clinicId}/booking-policies/history', [ClinicBookingPoliciesController::class, 'history'])->whereUuid('clinicId')->middleware('throttle:booking-policy-read');
    // Example amounts (HAG-149): a read, sent as POST because it carries the unsaved form.
    Route::post('clinics/{clinicId}/booking-policies/example', [ClinicBookingPoliciesController::class, 'example'])->whereUuid('clinicId')->middleware('throttle:booking-policy-read');
    Route::put('clinics/{clinicId}/booking-policies', [ClinicBookingPoliciesController::class, 'update'])->whereUuid('clinicId')->middleware(['idempotent', 'throttle:booking-policy-write']);

    // Weekly schedules (4.3): the doctor's own or a clinic's; version via If-Match.
    Route::get('schedules', [SchedulesController::class, 'index']);
    Route::post('schedules', [SchedulesController::class, 'store']);
    Route::get('schedules/{scheduleId}', [SchedulesController::class, 'show'])->whereUuid('scheduleId');
    Route::patch('schedules/{scheduleId}', [SchedulesController::class, 'update'])->whereUuid('scheduleId');
    Route::delete('schedules/{scheduleId}', [SchedulesController::class, 'destroy'])->whereUuid('scheduleId');

    // Exceptions (4.4): leave, closures, unavailability and special hours (D-11).
    Route::get('schedule-exceptions', [ScheduleExceptionsController::class, 'index']);
    Route::post('schedule-exceptions', [ScheduleExceptionsController::class, 'store']);
    Route::delete('schedule-exceptions/{exceptionId}', [ScheduleExceptionsController::class, 'destroy'])->whereUuid('exceptionId');

    // Holds (4.7): Idempotency-Key required; 10 a minute per user (Phase 4 plan Q11).
    Route::post('availability/holds', [HoldsController::class, 'store'])->middleware(['idempotent', 'throttle:holds']);
    Route::delete('availability/holds/{reservationId}', [HoldsController::class, 'destroy'])->whereUuid('reservationId');
});
