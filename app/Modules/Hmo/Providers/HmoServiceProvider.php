<?php

namespace App\Modules\Hmo\Providers;

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\Services\HmoNormalizationService;
use Illuminate\Support\ServiceProvider;

/** HMO directory (Phase 7A). No routes yet: import, matching and memberships arrive in 7A-2 to 7A-4. */
final class HmoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HmoNameNormalizer::class, HmoNormalizationService::class);
    }
}
