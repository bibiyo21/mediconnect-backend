<?php

use App\Modules\Accreditation\Http\Controllers\AcceptedHmosController;
use App\Modules\Accreditation\Http\Controllers\AdminAccreditationReviewController;
use App\Modules\Accreditation\Http\Controllers\ClinicAccreditationsController;
use Illuminate\Support\Facades\Route;

/*
 * HMO acceptance and accreditation (api-specification.md §2.3, §2.4, §2.15), under /api/v1. The two public reads return only verified,
 * in-date rows of listed organizations (D-29). Verification is an administrator's (`hmos.verify`), never the submitter's.
 */
Route::middleware('throttle:120,1')->group(function () {
    Route::get('doctors/{doctorId}/accepted-hmos', [AcceptedHmosController::class, 'index'])->whereUuid('doctorId');
    Route::get('clinics/{clinicId}/accredited-hmos', [ClinicAccreditationsController::class, 'published'])->whereUuid('clinicId');
});

Route::middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied'])->group(function () {
    $manage = 'hmo.permission:hmos.manage_accreditation';

    Route::get('doctors/{doctorId}/accepted-hmos/records', [AcceptedHmosController::class, 'records'])->whereUuid('doctorId')->middleware(['throttle:hmo-read', $manage]);
    Route::post('doctors/{doctorId}/accepted-hmos', [AcceptedHmosController::class, 'store'])->whereUuid('doctorId')->middleware(['throttle:hmo-admin-write', $manage, 'idempotent']);
    Route::delete('doctors/{doctorId}/accepted-hmos/{id}', [AcceptedHmosController::class, 'destroy'])->whereUuid(['doctorId', 'id'])->middleware(['throttle:hmo-admin-write', $manage]);

    Route::prefix('clinics/{clinicId}/locations/{locationId}/hmo-accreditations')->whereUuid(['clinicId', 'locationId'])->group(function () use ($manage) {
        Route::get('/', [ClinicAccreditationsController::class, 'index'])->middleware(['throttle:hmo-read', $manage]);
        Route::post('/', [ClinicAccreditationsController::class, 'store'])->middleware(['throttle:hmo-admin-write', $manage, 'idempotent']);
        Route::delete('{id}', [ClinicAccreditationsController::class, 'destroy'])->whereUuid('id')->middleware(['throttle:hmo-admin-write', $manage]);
        Route::post('{id}/documents', [ClinicAccreditationsController::class, 'upload'])->whereUuid('id')->middleware(['throttle:uploads', $manage]);
    });

    Route::prefix('admin/hmo-reviews')->group(function () {
        $verify = 'hmo.permission:hmos.verify';
        Route::get('acceptances', [AdminAccreditationReviewController::class, 'acceptances'])->middleware(['throttle:hmo-read', $verify]);
        Route::get('accreditations', [AdminAccreditationReviewController::class, 'accreditations'])->middleware(['throttle:hmo-read', $verify]);
        Route::get('accreditations/{id}', [AdminAccreditationReviewController::class, 'show'])->whereUuid('id')->middleware(['throttle:hmo-read', $verify]);
        Route::get('accreditations/{id}/documents/{documentId}/file', [AdminAccreditationReviewController::class, 'file'])->whereUuid(['id', 'documentId'])->middleware(['throttle:hmo-read', $verify]);
        foreach (['verify', 'reject'] as $action) {
            Route::post("acceptances/{id}/{$action}", [AdminAccreditationReviewController::class, "{$action}Acceptance"])->whereUuid('id')->middleware(['throttle:hmo-admin-write', $verify, 'idempotent']);
            Route::post("accreditations/{id}/{$action}", [AdminAccreditationReviewController::class, "{$action}Accreditation"])->whereUuid('id')->middleware(['throttle:hmo-admin-write', $verify, 'idempotent']);
        }
    });
});
