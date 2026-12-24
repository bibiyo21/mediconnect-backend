<?php

namespace App\Modules\Authentication\Http\Middleware;

use App\Modules\Authentication\Exceptions\AuthFailure;
use App\Modules\Authentication\Models\PersonalAccessToken;
use App\Modules\Authentication\Services\MfaService;
use App\Modules\Users\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks sign-ins that still owe MFA enrollment (privileged roles,
 * rbac-permissions.md §2). Such sign-ins may only reach MFA setup and logout.
 *
 * A token carries its access as abilities, decided again at each renewal. A
 * browser session is never renewed, so its roles are checked on each request:
 * with a role that needs MFA it must have given the second factor itself and
 * the account must still be enrolled. One that signed in before the role was
 * granted sets MFA up, or, if that was done elsewhere, signs in again. The last
 * gets 401 UNAUTHENTICATED, so no client offers to set up what is already on
 * (review-book4 A-2).
 */
final class EnsureMfaSatisfied
{
    public function __construct(private readonly MfaService $mfa) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        $satisfied = $token instanceof PersonalAccessToken
            ? $token->can('*')
            : $this->sessionSatisfies($request, $user);

        if (! $satisfied) {
            throw ! $token instanceof PersonalAccessToken && $this->mfa->isEnrolled($user)
                ? AuthFailure::invalidRefreshToken() // "Your session has ended", as for any ended sign-in
                : AuthFailure::mfaRequired();
        }

        return $next($request);
    }

    private function sessionSatisfies(Request $request, User $user): bool
    {
        if (! $request->hasSession() || $request->session()->get('auth.mfa_satisfied') !== true) {
            return false;
        }

        // The roles are read once per request and shared with the permission checks that follow.
        return ! $this->mfa->isRequiredByRole($user)
            || ($request->session()->get('auth.mfa_verified') === true && $this->mfa->isEnrolled($user));
    }
}
