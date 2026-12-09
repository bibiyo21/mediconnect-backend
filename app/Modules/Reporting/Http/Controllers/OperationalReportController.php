<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Reporting\Http\Requests\OperationalReportRequest;
use App\Modules\Reporting\Http\Resources\OperationalReportResource;
use App\Modules\Reporting\Services\OperationalReport;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class OperationalReportController
{
    /**
     * Operational report.
     *
     * Needs `reports.view`. Counts of bookings and money totals for a period of at most 92 Asia/Manila days. Platform roles see
     * everything; a doctor sees their own appointments; a clinic manager sees their clinic locations (no online bookings).
     * `money` is null without `payments.view` for that scope.
     */
    public function __invoke(OperationalReportRequest $request, OperationalReport $report): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(new OperationalReportResource([
            'from' => $request->string('from')->value(),
            'to' => $request->string('to')->value(),
            'timezone' => OperationalReportRequest::TIMEZONE,
            ...$report->for($user, $request->start(), $request->end()),
        ]));
    }
}
