<?php

namespace App\Modules\Authentication\Http\Controllers;

use App\Modules\Authentication\Actions\ChangePassword;
use App\Modules\Authentication\Http\Requests\ChangePasswordRequest;
use App\Modules\Authentication\Models\PersonalAccessToken;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** POST /auth/change-password. */
final class PasswordChangeController
{
    /**
     * Change my password.
     *
     * Every other device is signed out; this one stays signed in. A wrong current password is 422 (`current_password`). After a lost
     * answer, do not repeat it blindly: the current password may already be the new one.
     */
    public function __invoke(ChangePasswordRequest $request, ChangePassword $change): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        $deviceId = $token instanceof PersonalAccessToken ? $token->user_device_id
            : ($request->hasSession() ? $request->session()->get('auth.device_id') : null);

        $change->handle($user, (string) $request->input('current_password'), (string) $request->input('password'), $deviceId);

        if (! $token instanceof PersonalAccessToken && $request->hasSession()) {
            $request->session()->regenerate();
        }

        return ApiResponse::success(message: 'Your password was changed. Your other devices were signed out.');
    }
}
