<?php

namespace App\Modules\Payouts\Http\Controllers;

use App\Modules\Payouts\Http\Requests\ListMyPayoutsRequest;
use App\Modules\Payouts\Http\Resources\MyEarningsResource;
use App\Modules\Payouts\Http\Resources\PayoutResource;
use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Services\PayoutAccounts;
use App\Modules\Payouts\Services\PayoutOperations;
use App\Modules\Payouts\Services\PayoutReader;
use App\Modules\Payouts\Services\PayoutScope;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in doctor's own money, read only. The doctor comes from the account, never from the request. */
final class MyEarningsController
{
    public function __construct(private readonly PayoutScope $scope) {}

    /** What can be paid to me now, and the account it would go to (last four digits only). */
    public function show(Request $request, PayoutOperations $operations, PayoutAccounts $accounts): JsonResponse
    {
        $doctorId = $this->doctorId($this->user($request));

        return ApiResponse::success(new MyEarningsResource([
            'account' => $accounts->active($doctorId),
            'withdrawable' => $operations->withdrawableParts($doctorId),
            'currency' => (string) config('payouts.currency'),
            'minimum_amount' => (int) config('payouts.minimum_amount'),
            'hold_days_after_completion' => (int) config('payouts.hold_days_after_completion'),
        ]));
    }

    /** My payouts, newest first. Finance notes and staff ids are not included. */
    public function payouts(ListMyPayoutsRequest $request, PayoutReader $reader): JsonResponse
    {
        $user = $this->user($request);
        $doctorId = $this->doctorId($user);
        $page = $reader->forDoctor($doctorId, $request->validated('status'), (int) ($request->validated('per_page') ?? 25));
        $items = $page->items();
        $accounts = $reader->accountsFor($items);
        $doctors = $reader->doctors($items);

        return ApiResponse::success(
            PayoutResource::collection(array_map(fn (DoctorPayout $p) => [
                'payout' => $p, 'account' => $accounts[$p->payout_account_id] ?? null, 'doctor_name' => $doctors[$p->doctor_profile_id]['name'] ?? null,
                'global' => false, 'can_approve' => false,
            ], $items)),
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    private function doctorId(User $user): string
    {
        $doctorId = $this->scope->doctorId($user, 'payouts.view');
        abort_if($doctorId === null, 403, 'Only a doctor has earnings here.');

        return $doctorId;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
