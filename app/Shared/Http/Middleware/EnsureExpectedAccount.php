<?php

namespace App\Shared\Http\Middleware;

use App\Shared\Enums\ErrorCode;
use App\Shared\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A safety check against saving one person's form into another person's record (review 6W-7 M-1). Browser windows share one session
 * cookie, so a window may still show account A after B signed in. A client may name the account it believes is signed in; a different
 * one is refused with 409 ACCOUNT_CHANGED before anything is read or written.
 *
 * It never grants anything and is never a credential: without the header nothing changes. The value is not logged.
 *
 * Runs right after authentication (see the priority list in bootstrap/app.php): before sign-in heartbeats, rate limits, route model
 * binding, permissions, validation and idempotency storage.
 */
final class EnsureExpectedAccount
{
    public const HEADER = 'X-Account-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = $request->headers->get(self::HEADER);
        // Only routes that require a signed-in account: a public one (sign-in itself) must not be refused over a leftover cookie.
        $protected = $expected !== null && collect($request->route()?->gatherMiddleware() ?? [])
            ->contains(fn (mixed $m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:')));
        $user = $protected ? $request->user() : null;

        if ($user !== null && strcasecmp(trim((string) $expected), (string) $user->getAuthIdentifier()) !== 0) {
            return ApiResponse::error(ErrorCode::AccountChanged);
        }

        return $next($request);
    }
}
