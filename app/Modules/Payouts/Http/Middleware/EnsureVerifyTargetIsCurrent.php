<?php

namespace App\Modules\Payouts\Http\Middleware;

use App\Modules\Payouts\Exceptions\PayoutRefused;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds a verify request to the doctor's account as it is now (HAG-83, review-payoutverify m-3). It runs before `idempotent`, so a replayed
 * Idempotency-Key is judged against the current account too: once the account has changed, a replay is a fresh 409 payout_account_changed,
 * never the stored 200 `VERIFIED` of an account that is no longer the active one. PayoutAccounts::verify() repeats the check under lock; this
 * one only reads, and lets everything else (no account, bad input, unknown doctor) fall through to the normal answers.
 */
final class EnsureVerifyTargetIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $accountId = $request->input('account_id');
        $doctorId = $request->route('doctorProfileId');
        if (is_string($accountId) && Str::isUuid($accountId) && is_string($doctorId)) {
            $active = DB::table('payout_accounts')->where('doctor_profile_id', $doctorId)->where('status', 'ACTIVE')->value('id');
            if (is_string($active) && $active !== strtolower($accountId)) {
                throw new PayoutRefused('payout_account_changed', 'The doctor\'s payout account has changed since you looked at it. Read the account again and check the new details before verifying.');
            }
        }

        return $next($request);
    }
}
