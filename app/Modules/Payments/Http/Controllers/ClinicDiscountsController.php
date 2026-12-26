<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Requests\ClinicBalancesRequest;
use App\Modules\Payments\Http\Requests\RecordLawfulDiscountRequest;
use App\Modules\Payments\Http\Requests\VoidLawfulDiscountRequest;
use App\Modules\Payments\Http\Resources\LawfulDiscountResource;
use App\Modules\Payments\Http\Resources\LawfulDiscountRowResource;
use App\Modules\Payments\Services\ClinicPaymentLists;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** The discount the law gives a senior citizen or a person with disability, recorded by the clinic (booking fees increment 14). */
final class ClinicDiscountsController
{
    public function __construct(private readonly ClinicPaymentRecords $records, private readonly ClinicPaymentLists $lists) {}

    /**
     * Record the lawful discount of a completed self-pay visit.
     *
     * Clinic managers and clinic staff of the visit's location only, never for a visit they booked or their own or a dependant's. Behind
     * the clinic booking settings (404 while off). The amount is what staff worked out, never above what is still due: the server
     * calculates no legal percentage. `id_checked` confirms that staff saw the ID; no ID number, name or health detail is asked or kept.
     * It is not a payment. One live discount a visit: a second is 409 `already_recorded` until Finance voids the first. Needs an
     * `Idempotency-Key`.
     */
    public function store(RecordLawfulDiscountRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(new LawfulDiscountResource($this->records->discount($user, $id, (string) $request->validated('kind'), (int) $request->validated('amount'))), status: 201);
    }

    /**
     * List lawful discounts, live and voided, newest first.
     *
     * `payments.view` at global scope, or a clinic manager for their own locations.
     */
    public function index(ClinicBalancesRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $clinic = $request->validated('clinic_id');
        $page = $this->lists->discounts($user, $clinic === null ? null : (string) $clinic, (int) ($request->validated('page') ?? 1), (int) ($request->validated('per_page') ?? 25));

        return ApiResponse::success(LawfulDiscountRowResource::collection($page->items()),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /**
     * Void a wrong lawful discount.
     *
     * Finance, with a fresh step-up, a `reason` and an `Idempotency-Key`. Not for your clinic or your own visit. What is due at the clinic
     * rises again.
     */
    public function void(VoidLawfulDiscountRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(new LawfulDiscountResource($this->records->voidDiscount($user, $id, (string) $request->validated('reason'))));
    }
}
