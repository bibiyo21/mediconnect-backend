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
     * Record what the patient paid at the clinic.
     *
     * Clinic managers and clinic staff of the visit's location only, never for a visit they booked or their own or a dependant's. The
     * visit must be COMPLETED. Needs an `Idempotency-Key`. An HMO visit the HMO did not cover: the patient must have agreed to pay, one
     * record a visit, and platform commission on the collected amount is added to what the clinic owes. A self-pay visit with accepted
     * terms (while clinic booking settings are on): `method` is required, part-payments are allowed up to what is still due
     * (`due_at_clinic` on the appointment), and no commission is charged. Nothing is collected now.
     *
     * A self-pay record should send `expected_balance`, the `due_at_clinic` its form showed: when that rest has changed meanwhile the
     * answer is 409 `balance_changed` and nothing is written. Without it any amount up to what is still due is recorded, so two people can
     * record the same money as two part-payments. Ignored for an HMO visit.
     */
    public function store(RecordClinicPaymentRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $collected = (int) $request->validated('amount_collected');
        $reason = $request->validated('shortfall_reason');

        $method = $request->validated('method');
        $reference = $request->validated('reference');
        $expected = $request->validated('expected_balance');

        return ApiResponse::success(new ClinicPaymentResource($this->records->record($user, $id, $collected, $reason === null ? null : (string) $reason,
            $method === null ? null : (string) $method, $reference === null ? null : (string) $reference, $expected === null ? null : (int) $expected)), status: 201);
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
