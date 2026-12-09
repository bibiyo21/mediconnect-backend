<?php

use App\Modules\Reporting\Http\Controllers\OperationalReportController;
use Illuminate\Support\Facades\Route;

/* Reporting module routes, under /api/v1 (api-specification.md §2.15). Read-only. What a caller sees is narrowed by ReportScope. */
Route::get('admin/reports', OperationalReportController::class)
    ->middleware(['auth:sanctum', 'signin.valid', 'mfa.satisfied', 'can:reports.view', 'throttle:30,1']);
