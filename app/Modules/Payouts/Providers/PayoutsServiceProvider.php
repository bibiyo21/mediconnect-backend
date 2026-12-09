<?php

namespace App\Modules\Payouts\Providers;

use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Policies\PayoutPolicy;
use App\Shared\Services\Fingerprint;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Doctor payouts by manual bank transfer (D-08). No payout rail is integrated. */
final class PayoutsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(DoctorPayout::class, PayoutPolicy::class);

        $who = fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? Fingerprint::ip($request->ip()));
        RateLimiter::for('payout-write', fn (Request $request) => Limit::perMinute((int) config('payouts.limits.write_per_minute'))->by('payout-write:'.$who($request)));
        RateLimiter::for('payout-read', fn (Request $request) => Limit::perMinute((int) config('payouts.limits.read_per_minute'))->by('payout-read:'.$who($request)));

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');
    }
}
