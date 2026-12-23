<?php

namespace App\Modules\Authentication\Http\Controllers;

use App\Modules\Authentication\Http\Requests\DeletionStatusRequest;
use App\Modules\Users\Contracts\Accounts;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** POST /auth/account/deletion-status (review 6W-7 m-2). */
final class DeletionStatusController
{
    /**
     * Was my deletion request received?
     *
     * For a client that lost the answer to POST /auth/account/deletion-request: that request signs the person out, and signing in again
     * cancels it. Send the same `receipt`. No sign-in, and nothing changes. An unknown receipt, a cancelled request and a finished
     * deletion all answer `received: false`; on false, tell the person to check their email or messages.
     */
    public function __invoke(DeletionStatusRequest $request, Accounts $accounts): JsonResponse
    {
        $requestedAt = $accounts->deletionRequestedAt(hash('sha256', strtolower((string) $request->input('receipt'))));

        return ApiResponse::success([
            'received' => $requestedAt !== null,
            /** @var string|null */
            'deletion_scheduled_for' => $requestedAt?->addDays((int) config('mediconnect.account_deletion_grace_days'))->toIso8601ZuluString(),
        ]);
    }
}
