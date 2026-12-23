<?php

namespace App\Modules\Rbac\Providers;

use App\Modules\Rbac\Console\BootstrapSuperAdmin;
use App\Modules\Rbac\Console\ExpireRoleGrantRequests;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\DatabaseCallerAuthority;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\CallerAuthority;
use App\Shared\Services\Fingerprint;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class RbacServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AssignsRoles::class, RoleAssignment::class);
        $this->app->bind(CallerAuthority::class, DatabaseCallerAuthority::class);
    }

    public function boot(): void
    {
        // Two-person grant of FINANCE_OFFICER (HAG-87): only an active SUPER_ADMIN, and only while it also holds roles.manage. The role is named
        // on purpose: if roles.manage is ever given to another role, that role still cannot ask for or approve a finance grant.
        Gate::define('manage-role-grants', fn (User $user) => $user->hasRole(Role::SuperAdmin->value) && $user->can('roles.manage'));

        // 6P-4: resetting another person's two-step sign-in.
        Gate::define('reset-staff-mfa', fn (User $user) => $user->hasRole(Role::SuperAdmin->value) && $user->can('security.manage_sessions'));

        $who = fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? Fingerprint::ip($request->ip()));
        RateLimiter::for('role-grant-write', fn (Request $request) => Limit::perMinute((int) config('rbac.grant_requests.limits.write_per_minute'))->by('role-grant-write:'.$who($request)));
        RateLimiter::for('role-grant-read', fn (Request $request) => Limit::perMinute((int) config('rbac.grant_requests.limits.read_per_minute'))->by('role-grant-read:'.$who($request)));

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireRoleGrantRequests::class, BootstrapSuperAdmin::class]);
        }

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');
    }
}
