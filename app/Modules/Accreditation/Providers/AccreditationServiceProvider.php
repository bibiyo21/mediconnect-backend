<?php

namespace App\Modules\Accreditation\Providers;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Accreditation\Services\HmoEligibilityService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Doctor HMO acceptance and clinic accreditation (§12.8, §12.9). Middleware aliases and `hmo-*` limiters come from the Hmo provider. */
final class AccreditationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HmoEligibility::class, HmoEligibilityService::class);
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');
    }
}
