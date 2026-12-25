<?php

namespace App\Modules\Authentication\Http\Controllers;

use App\Modules\Authentication\Exceptions\AuthFailure;
use App\Modules\Authentication\Http\Requests\CurrentPasswordRequest;
use App\Modules\Authentication\Http\Requests\MfaCodeRequest;
use App\Modules\Authentication\Models\PersonalAccessToken;
use App\Modules\Authentication\Models\UserDevice;
use App\Modules\Authentication\Services\CurrentPassword;
use App\Modules\Authentication\Services\DeviceRevocation;
use App\Modules\Authentication\Services\IssuedSession;
use App\Modules\Authentication\Services\MfaService;
use App\Modules\Authentication\Services\SessionIssuer;
use App\Modules\Authentication\Services\StepUp;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POST /auth/mfa/totp/setup, /auth/mfa/totp/confirm, /auth/mfa/step-up, /auth/mfa/recovery-codes.
 */
final class MfaController
{
    public function __construct(private readonly MfaService $mfa) {}

    /**
     * Start setting up two-step verification.
     *
     * Needs the current password (422 `current_password`). Refused with 409 while it is already on.
     */
    public function setup(CurrentPasswordRequest $request, CurrentPassword $password): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $password->confirm($user, (string) $request->input('current_password'));

        return ApiResponse::success($this->mfa->startEnrollment($user), message: 'Add this account to your authenticator app, then confirm with a code.');
    }

    /**
     * Confirms enrollment and upgrades the current sign-in to full access.
     * Recovery codes are returned once and never again.
     */
    public function confirm(MfaCodeRequest $request, SessionIssuer $issuer, DeviceRevocation $revocation): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $recoveryCodes = $this->mfa->confirmEnrollment($user, (string) $request->input('code'));

        $session = null;
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->device) {
            $device = $token->device;
            $session = DB::transaction(function () use ($user, $device, $issuer, $revocation) {
                // An administrator's reset holds this lock while it ends every session: never hand one out after it.
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                if (! $this->mfa->isEnrolled($user)) {
                    throw AuthFailure::invalidCode();
                }
                // Earlier refresh tokens of this device were issued before MFA: end them.
                $revocation->revokeRefreshTokens($device);
                // This sign-in has now given the second factor itself.
                $device->forceFill(['mfa_verified_at' => now()])->save();

                return $issuer->rotateTokens($device, $user, (string) Str::uuid7(), fullAccess: true);
            });
        } elseif ($request->hasSession()) {
            // On the device row too: the realtime sweep cannot read the session.
            UserDevice::where('user_id', $user->id)->whereKey($request->session()->get('auth.device_id'))->update(['mfa_verified_at' => now()]);
            $request->session()->put('auth.mfa_satisfied', true);
            $request->session()->put('auth.mfa_verified', true);
            $request->session()->regenerate();
        }

        return ApiResponse::success($this->enrolled($recoveryCodes, $session), message: 'Multi-factor authentication is on. Store the recovery codes somewhere safe.');
    }

    /**
     * `device_id`, `mfa` and `tokens` only for an app, whose tokens are replaced by this sign-in.
     *
     * @param  list<string>  $recoveryCodes
     * @return array{recovery_codes: list<string>, device_id?: string, mfa?: array{setup_required: bool, setup_url: string|null}, tokens?: array{token_type: 'Bearer', access_token: string|null, access_token_expires_at: string|null, refresh_token: string|null, refresh_token_expires_at: string|null}}
     */
    private function enrolled(array $recoveryCodes, ?IssuedSession $session): array
    {
        return ['recovery_codes' => $recoveryCodes] + ($session?->toArray() ?? []);
    }

    /**
     * Make new recovery codes.
     *
     * Needs the current password and a fresh step-up. The old codes stop working. The new ones are in this answer only: if it is lost,
     * make another set.
     */
    public function recoveryCodes(CurrentPasswordRequest $request, CurrentPassword $password): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $password->confirm($user, (string) $request->input('current_password'));

        return ApiResponse::success(['recovery_codes' => $this->mfa->regenerateRecoveryCodes($user)], message: 'Store the new recovery codes somewhere safe. The old ones no longer work.');
    }

    public function stepUp(MfaCodeRequest $request, StepUp $stepUp): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->mfa->verify($user, (string) $request->input('code'), null)) {
            throw AuthFailure::invalidCode();
        }

        return ApiResponse::success(['step_up_expires_at' => $stepUp->record($request, $user)]);
    }
}
