<?php

namespace App\Modules\Appointments\Http\Controllers;

use App\Modules\Appointments\Http\Requests\HoldTermsRequest;
use App\Modules\Appointments\Http\Resources\HoldTermsResource;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class HoldTermsController
{
    public function __construct(private readonly HoldTerms $terms) {}

    /**
     * The terms of booking a held time.
     *
     * What it costs, how it can be paid and until when it can be cancelled free, as the server works them out now. 404 for a hold that is
     * not yours and while clinic booking settings are not switched on; `409 SLOT_UNAVAILABLE` when the hold ended or was used, or the time
     * can no longer be booked.
     */
    public function __invoke(HoldTermsRequest $request, string $reservationId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $terms = $this->terms->for($reservationId, $user, (string) ($request->validated('payer_type') ?? 'SELF_PAY'));

        return ApiResponse::success(new HoldTermsResource([...$terms, 'reservation_id' => $reservationId]));
    }
}
