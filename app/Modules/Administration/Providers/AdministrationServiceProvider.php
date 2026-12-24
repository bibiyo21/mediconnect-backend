<?php

namespace App\Modules\Administration\Providers;

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Administration\Services\DatabaseSettings;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AdministrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Settings::class, DatabaseSettings::class);
    }

    public function boot(): void
    {
        // `users.view` is also held at clinic scope (rbac-permissions.md §5, footnote 1); the platform-wide account reads need it at G.
        Gate::define('view-platform-users', fn (User $user) => $user->can('users.view') && Role::anyHoldsGlobally($user->getRoleNames()->all(), 'users.view'));

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');
    }
}
