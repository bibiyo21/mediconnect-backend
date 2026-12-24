<?php

use App\Modules\Accreditation\Services\ClinicAccreditations;
use App\Modules\Accreditation\Services\DoctorAcceptances;
use App\Modules\Administration\Providers\AdministrationServiceProvider;
use App\Modules\Hmo\Services\CoverageDecisions;
use App\Modules\Hmo\Services\HmoMatcher;
use App\Modules\Hmo\Services\HmoMemberships;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Modules\Payments\Services\ClinicPaymentLists;
use App\Modules\Payouts\Http\Controllers\MyEarningsController;
use App\Modules\Payouts\Policies\PayoutPolicy;
use App\Modules\Reporting\Services\ReportScope;
use Illuminate\Routing\Route;
use Tests\TestCase;

/*
 * `can:<permission>` only says a role holds the permission, not for whom. Where config/rbac.php grants it to any role below G, the route
 * must narrow or refuse in code, and be listed here with the class that does it.
 */

uses(TestCase::class);

/** @return array<string, class-string> "METHOD uri" => the class that narrows it */
function narrowed_routes(): array
{
    return [
        'GET api/v1/admin/overview' => AdministrationServiceProvider::class,
        'GET api/v1/admin/users' => AdministrationServiceProvider::class,
        'GET api/v1/admin/users/{userId}' => AdministrationServiceProvider::class,
        'GET api/v1/admin/clinic-payments' => ClinicPaymentLists::class,
        'GET api/v1/admin/clinic-payments/balances' => ClinicPaymentLists::class,
        'GET api/v1/doctors/me/earnings' => MyEarningsController::class,
        'GET api/v1/doctors/me/payouts' => MyEarningsController::class,
        'GET api/v1/admin/payouts' => PayoutPolicy::class,
        'GET api/v1/admin/payouts/{id}' => PayoutPolicy::class,
        'GET api/v1/admin/doctors/{doctorProfileId}/payout-account' => PayoutPolicy::class,
        'GET api/v1/patients/me/hmo-memberships' => HmoMemberships::class,
        'POST api/v1/patients/me/hmo-memberships' => HmoMemberships::class,
        'PATCH api/v1/patients/me/hmo-memberships/{id}' => HmoMemberships::class,
        'DELETE api/v1/patients/me/hmo-memberships/{id}' => HmoMemberships::class,
        'POST api/v1/hmos/match' => HmoMatcher::class,
        'GET api/v1/hmos/submissions' => HmoSubmissions::class,
        'POST api/v1/hmos/submissions' => HmoSubmissions::class,
        'GET api/v1/hmos/coverage-checks' => CoverageDecisions::class,
        'PATCH api/v1/hmos/coverage-checks/{id}' => CoverageDecisions::class,
        'GET api/v1/doctors/{doctorId}/accepted-hmos/records' => DoctorAcceptances::class,
        'POST api/v1/doctors/{doctorId}/accepted-hmos' => DoctorAcceptances::class,
        'DELETE api/v1/doctors/{doctorId}/accepted-hmos/{id}' => DoctorAcceptances::class,
        'GET api/v1/clinics/{clinicId}/locations/{locationId}/hmo-accreditations' => ClinicAccreditations::class,
        'POST api/v1/clinics/{clinicId}/locations/{locationId}/hmo-accreditations' => ClinicAccreditations::class,
        'DELETE api/v1/clinics/{clinicId}/locations/{locationId}/hmo-accreditations/{id}' => ClinicAccreditations::class,
        'POST api/v1/clinics/{clinicId}/locations/{locationId}/hmo-accreditations/{id}/documents' => ClinicAccreditations::class,
        'GET api/v1/admin/reports' => ReportScope::class,
    ];
}

it('names the narrowing class for every route whose permission some role holds below G', function () {
    $below = [];
    foreach ((array) config('rbac.grants') as $grants) {
        $below += array_filter($grants, fn (string $scope) => $scope !== 'G');
    }

    $found = [];
    foreach (app('router')->getRoutes() as $route) {
        /** @var Route $route */
        foreach ($route->gatherMiddleware() as $middleware) {
            // `hmo.permission:` is `can:` that also audits the refusal.
            if (is_string($middleware) && preg_match('/^(?:can|hmo\.permission):([^,]+)/', $middleware, $m) === 1 && isset($below[$m[1]])) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $found["{$method} {$route->uri()}"] = $m[1];
                }
            }
        }
    }

    // Both ways: an unlisted route fails, and so does a listed one that is gone.
    expect(array_values(array_diff(array_keys($found), array_keys(narrowed_routes()))))->toBe([])
        ->and(array_values(array_diff(array_keys(narrowed_routes()), array_keys($found))))->toBe([])
        ->and(array_values(array_filter(narrowed_routes(), fn (string $class) => ! class_exists($class))))->toBe([]);
});
