<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Requests\ClinicBalancesRequest;
use App\Modules\Payments\Http\Requests\ListClinicPaymentsRequest;
use App\Modules\Payments\Http\Resources\ClinicBalanceResource;
use App\Modules\Payments\Http\Resources\ClinicPaymentRowResource;
use App\Modules\Payments\Services\ClinicPaymentLists;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/** Lists for Finance and clinic managers. Holding `payments.view` as a doctor or patient is not enough. */
final class AdminClinicPaymentsController
{
    public function __construct(private readonly ClinicPaymentLists $lists) {}

    /**
     * List clinic payments, or the visits still to record or collect.
     *
     * `payments.view` at global scope, or a clinic manager for their own locations. `view=recorded` (default) and `voided` show records,
     * newest first; `missing` shows self-pay HMO visits without a live record, oldest first, grouped by `missing_group`; `balance_due`
     * shows completed self-pay visits with money still to collect at the clinic, oldest first (empty while clinic booking settings are off).
     */
    public function index(ListClinicPaymentsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $clinic = $request->validated('clinic_id');
        $page = $this->lists->records($user, (string) ($request->validated('view') ?? 'recorded'), $clinic === null ? null : (string) $clinic,
            $request->start(), $request->end(), (int) ($request->validated('page') ?? 1), (int) ($request->validated('per_page') ?? 25));

        return ApiResponse::success(ClinicPaymentRowResource::collection($page->items()), meta: $this->meta($page));
    }

    /**
     * List the commission each clinic owes, largest first.
     *
     * Read from the ledger. It is owed, not received, and nothing collects it. Clinics that owe nothing are left out. A clinic manager
     * sees only the commission from their own locations.
     */
    public function balances(ClinicBalancesRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $clinic = $request->validated('clinic_id');
        $page = $this->lists->balances($user, $clinic === null ? null : (string) $clinic, (int) ($request->validated('page') ?? 1), (int) ($request->validated('per_page') ?? 25));

        return ApiResponse::success(ClinicBalanceResource::collection($page->items()), meta: $this->meta($page));
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $page
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }
}
