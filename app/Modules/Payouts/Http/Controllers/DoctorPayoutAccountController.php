<?php

namespace App\Modules\Payouts\Http\Controllers;

use App\Modules\Payouts\Http\Requests\SetPayoutAccountRequest;
use App\Modules\Payouts\Http\Requests\VerifyPayoutAccountRequest;
use App\Modules\Payouts\Http\Resources\PayoutAccountResource;
use App\Modules\Payouts\Http\Resources\PayoutSummaryResource;
use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Services\PayoutAccounts;
use App\Modules\Payouts\Services\PayoutOperations;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** A doctor's payout destination and withdrawable balance, for finance roles. No doctor-facing flow exists yet. */
final class DoctorPayoutAccountController
{
    public function __construct(private readonly PayoutAccounts $accounts, private readonly PayoutOperations $operations) {}

    /**
     * The doctor's active payout account and what can be paid now. Needs a global `payouts.view`.
     *
     * The account shows the bank, the holder's name and the last four digits only, with its verification status (`PENDING` until a second person
     * verifies it, then `VERIFIED`) and who set and who verified it.
     */
    public function show(Request $request, string $doctorProfileId): JsonResponse
    {
        Gate::forUser($this->user($request))->authorize('viewDoctorAccount', DoctorPayout::class);
        abort_unless(DB::table('doctor_profiles')->where('id', $doctorProfileId)->exists(), 404, 'Doctor not found.');

        return ApiResponse::success(new PayoutSummaryResource([
            'doctor_profile_id' => $doctorProfileId,
            'account' => $this->accounts->active($doctorProfileId),
            'withdrawable' => $this->operations->withdrawableParts($doctorProfileId),
            'currency' => (string) config('payouts.currency'),
            'minimum_amount' => (int) config('payouts.minimum_amount'),
            'hold_days_after_completion' => (int) config('payouts.hold_days_after_completion'),
            'account_change_hold_hours' => (int) config('payouts.account_change_hold_hours'),
        ]));
    }

    /**
     * Set the doctor's payout account.
     *
     * Needs `payouts.process`, a fresh step-up, a `reason` and an `Idempotency-Key`. Replaces the active account (which is kept, retired). The
     * number is stored encrypted and never returned; the same number cannot be active for two doctors. A new account blocks payouts for a
     * while (`account_change_hold_hours`). Sending the same number with another holder name or method is a change too (a new account, a new
     * hold, an audit entry). The new account is `PENDING`: no payout can be made to it until a different finance user verifies it (see
     * `POST .../verify`), and the doctor is notified. Refused with 409 `open_payout` while an approved payout waits (it may already have been transferred to the
     * current account), and with 403 for the doctor or a person who works with the doctor at a clinic.
     */
    public function update(SetPayoutAccountRequest $request, string $doctorProfileId): JsonResponse
    {
        $account = $this->accounts->set($doctorProfileId, [
            'method' => (string) $request->validated('method'), 'bank_code' => (string) $request->validated('bank_code'),
            'account_name' => (string) $request->validated('account_name'), 'account_number' => (string) $request->validated('account_number'),
        ], $this->user($request), (string) $request->validated('reason'));

        return ApiResponse::success(new PayoutAccountResource($account));
    }

    /**
     * Verify the doctor's payout account.
     *
     * Needs `payouts.process`, a fresh step-up, a `reason`, an `Idempotency-Key` and the `account_id` you have just read. A different person
     * from whoever set the account, and not the doctor or anyone who works with the doctor at a clinic (403). If the account was changed since
     * you read it, nothing is verified (409 `payout_account_changed`), and that includes a replay of an earlier `Idempotency-Key` for an account that has since been changed: read the account again first. Verification cannot be undone: a later change is a new account that
     * starts `PENDING` again. The doctor is notified, in the app (with the last four digits) and by a push with generic text only. Verifying an already verified account changes nothing. The 24 hour change hold is separate:
     * an account is payable when it is verified and the hold has passed.
     */
    public function verify(VerifyPayoutAccountRequest $request, string $doctorProfileId): JsonResponse
    {
        $account = $this->accounts->verify($doctorProfileId, (string) $request->validated('account_id'), $this->user($request), (string) $request->validated('reason'));

        return ApiResponse::success(new PayoutAccountResource($account));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
