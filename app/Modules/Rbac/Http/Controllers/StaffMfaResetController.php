<?php

namespace App\Modules\Rbac\Http\Controllers;

use App\Modules\Rbac\Http\Requests\ResetStaffMfaRequest;
use App\Modules\Rbac\Http\Resources\StaffMfaResetResource;
use App\Modules\Rbac\Services\RoleGrantRequests;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class StaffMfaResetController
{
    /**
     * Reset the two-step verification of a staff member who lost it.
     *
     * An active SUPER_ADMIN with `security.manage_sessions`, a fresh step-up, a `reason` and an `Idempotency-Key`; never yourself. All the
     * account's sessions end and its next sign-in must set two-step verification up again. For a FINANCE_OFFICER or SUPER_ADMIN account
     * this answers 202 with a request that a different SUPER_ADMIN must approve within 72 hours. 409 `mfa_not_enrolled` or
     * `request_already_pending`; 422 `not_staff` or `own_account`.
     */
    public function __invoke(ResetStaffMfaRequest $request, string $userId, RoleGrantRequests $requests): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $pending = $requests->resetMfa($actor, $userId, (string) $request->validated('reason'));

        return ApiResponse::success(new StaffMfaResetResource($pending),
            message: $pending === null ? 'Two-step verification was reset. The person sets it up again at the next sign-in.' : 'A different SUPER_ADMIN must approve this reset within 72 hours.',
            status: $pending === null ? 200 : 202);
    }
}
