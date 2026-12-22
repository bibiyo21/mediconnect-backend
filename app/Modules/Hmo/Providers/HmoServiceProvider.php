<?php

namespace App\Modules\Hmo\Providers;

use App\Modules\Hmo\Console\ImportHmoRegister;
use App\Modules\Hmo\Console\ScanHmoDuplicates;
use App\Modules\Hmo\Console\SeedHmoAliasCandidates;
use App\Modules\Hmo\Contracts\CoverageChecks;
use App\Modules\Hmo\Contracts\ErasesPatientMemberships;
use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Contracts\OwnPendingSubmissions;
use App\Modules\Hmo\Http\Middleware\RequireHmoPermission;
use App\Modules\Hmo\Services\CoverageChecksService;
use App\Modules\Hmo\Services\HmoMemberships;
use App\Modules\Hmo\Services\HmoNormalizationService;
use App\Modules\Hmo\Services\HmoOrganizationLocks;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Shared\Services\Fingerprint;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** HMO directory (Phase 7A): name normalization, matching, patient submissions, duplicate review, merge, plans, memberships and the official register import. Search lives in Discovery. */
final class HmoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HmoNameNormalizer::class, HmoNormalizationService::class);
        $this->app->bind(OrganizationLocks::class, HmoOrganizationLocks::class);
        $this->app->bind(CoverageChecks::class, CoverageChecksService::class);
        $this->app->bind(ErasesPatientMemberships::class, HmoMemberships::class);
        $this->app->bind(OwnPendingSubmissions::class, HmoSubmissions::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('hmo.permission', RequireHmoPermission::class);

        $who = fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? Fingerprint::ip($request->ip()));
        foreach (['hmo-match' => 'match_per_minute', 'hmo-submit' => 'submit_per_minute', 'hmo-read' => 'read_per_minute', 'hmo-admin-write' => 'admin_write_per_minute'] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute((int) config("hmo.limits.{$limit}"))->by("{$name}:".$who($request)));
        }

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([ScanHmoDuplicates::class, ImportHmoRegister::class, SeedHmoAliasCandidates::class]);
        }
    }
}
