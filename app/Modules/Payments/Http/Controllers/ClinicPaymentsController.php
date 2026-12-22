<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Requests\RecordClinicPaymentRequest;
use App\Modules\Payments\Http\Requests\VoidClinicPaymentRequest;
use App\Modules\Payments\Http\Resources\ClinicPaymentResource;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class ClinicPaymentsController
{
    public function __construct(private readonly ClinicPaymentRecords $records) {}

    /**
     * Record what the patient paid at the clinic for an HMO visit the HMO did not cover.
     *
     * Clinic managers and clinic staff of the visit's location only. The visit must be COMPLETED and the patient must have agreed to pay.
     * Needs an `Idempotency-Key`. Platform commission on the collected amount is added to what the clinic owes; nothing is collected now.
     */
    public function store(RecordClinicPaymentRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $collected = (int) $request->validated('amount_collected');
        $reason = $request->validated('shortfall_reason');

        return ApiResponse::success(new ClinicPaymentResource($this->records->record($user, $id, $collected, $reason === null ? null : (string) $reason)), status: 201);
    }

    /**
     * Void a wrong clinic payment record and reverse its commission.
     *
     * Finance, with a fresh step-up, a `reason` and an `Idempotency-Key`. Not for a record you made, your clinic or your own visit. The
     * clinic may then record the visit again.
     */
    public function void(VoidClinicPaymentRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(new ClinicPaymentResource($this->records->void($user, $id, (string) $request->validated('reason'))));
    }
}
