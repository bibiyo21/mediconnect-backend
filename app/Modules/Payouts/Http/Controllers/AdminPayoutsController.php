<?php

namespace App\Modules\Payouts\Http\Controllers;

use App\Modules\Payouts\Http\Requests\CancelPayoutRequest;
use App\Modules\Payouts\Http\Requests\CreatePayoutRequest;
use App\Modules\Payouts\Http\Requests\DecidePayoutRequest;
use App\Modules\Payouts\Http\Requests\ListPayoutsRequest;
use App\Modules\Payouts\Http\Requests\MarkPayoutPaidRequest;
use App\Modules\Payouts\Http\Resources\PayoutResource;
use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Payouts\Services\PayoutOperations;
use App\Modules\Payouts\Services\PayoutReader;
use App\Modules\Payouts\Services\PayoutScope;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manual doctor payouts (D-08). Finance roles (`payouts.process`) create, approve, mark paid and cancel, each with a fresh step-up and an
 * Idempotency-Key. Reading needs `payouts.view`: global roles see every payout, a doctor only their own.
 */
final class AdminPayoutsController
{
    public function __construct(
        private readonly PayoutOperations $operations,
        private readonly PayoutReader $reader,
        private readonly PayoutScope $scope,
    ) {}

    /** List payouts, newest first. A doctor gets only their own. */
    public function index(ListPayoutsRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $page = $this->reader->list($user, $request->validated('status'), $request->validated('doctor_profile_id'), (int) ($request->validated('per_page') ?? 25));
        $items = $page->items();
        $accounts = $this->reader->accountsFor($items);
        $doctors = $this->reader->doctors($items);

        return ApiResponse::success(
            PayoutResource::collection(array_map(fn (DoctorPayout $p) => $this->view($p, $accounts, $doctors, $user), $items)),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** One payout. Another doctor's payout, or one outside your scope, is 404. */
    public function show(Request $request, string $id): JsonResponse
    {
        return $this->respond($this->reader->find($this->user($request), $id), $request);
    }

    /**
     * Create a payout.
     *
     * Needs `payouts.process`, a fresh step-up and an `Idempotency-Key`. The amount (minor units) must be at least the minimum payout and no
     * more than the doctor's withdrawable balance. It is reserved at once, so it cannot be spent twice. Another person must approve it.
     */
    public function store(CreatePayoutRequest $request): JsonResponse
    {
        $payout = $this->operations->create((string) $request->validated('doctor_profile_id'), (int) $request->validated('amount'), $this->user($request));

        return $this->respond($payout, $request, 201);
    }

    /** Approve a payout. A different person from its creator, with a `reason`. Moves no money. */
    public function approve(DecidePayoutRequest $request, string $id): JsonResponse
    {
        return $this->respond($this->operations->approve($id, $this->user($request), (string) $request->validated('reason'), $this->expected($request)), $request);
    }

    /** Record that the bank transfer was made by hand, with the bank's reference. Final. */
    public function markPaid(MarkPayoutPaidRequest $request, string $id): JsonResponse
    {
        return $this->respond($this->operations->markPaid($id, $this->user($request), (string) $request->validated('bank_reference'), $this->expected($request)), $request);
    }

    /** Cancel a payout that is not yet paid, with a `reason`. The reserved amount returns to the doctor's balance. */
    public function cancel(CancelPayoutRequest $request, string $id): JsonResponse
    {
        return $this->respond($this->operations->cancel($id, $this->user($request), (string) $request->validated('reason'), (string) $request->validated('expected_status')), $request);
    }

    private function respond(DoctorPayout $payout, Request $request, int $status = 200): JsonResponse
    {
        $accounts = $this->reader->accountsFor([$payout]);
        $user = $this->user($request);
        $resource = new PayoutResource($this->view($payout, $accounts, $this->reader->doctors([$payout]), $user));

        return ApiResponse::success($resource, status: $status);
    }

    /**
     * @param  array<string, PayoutAccount>  $accounts
     * @param  array<string, array{name: string, user_id: string}>  $doctors
     * @return array{payout: DoctorPayout, account: PayoutAccount|null, doctor_name: string|null, global: bool, can_approve: bool}
     */
    private function view(DoctorPayout $payout, array $accounts, array $doctors, User $user): array
    {
        $global = $this->scope->isGlobal($user, 'payouts.view');

        return [
            'payout' => $payout,
            'account' => $accounts[$payout->payout_account_id] ?? null,
            'doctor_name' => $doctors[$payout->doctor_profile_id]['name'] ?? null,
            'global' => $global,
            'can_approve' => $payout->status === 'DRAFT' && $user->can('payouts.process') && $payout->created_by !== $user->id
                && ($doctors[$payout->doctor_profile_id]['user_id'] ?? null) !== $user->id,
        ];
    }

    private function expected(Request $request): ?string
    {
        $status = $request->input('expected_status');

        return is_string($status) ? $status : null;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
