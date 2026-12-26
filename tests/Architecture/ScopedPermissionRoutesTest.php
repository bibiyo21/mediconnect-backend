<?php

use App\Modules\Accreditation\Services\ClinicAccreditations;
use App\Modules\Accreditation\Services\DoctorAcceptances;
use App\Modules\Administration\Providers\AdministrationServiceProvider;
use App\Modules\Appointments\Services\AppointmentAccess;
use App\Modules\Appointments\Services\AwaitingAnswers;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Services\ClinicGuard;
use App\Modules\Consultations\Policies\ConsultationPolicy;
use App\Modules\Consultations\Services\ConsultationScope;
use App\Modules\Hmo\Http\Middleware\RequireHmoPermission;
use App\Modules\Hmo\Services\CoverageDecisions;
use App\Modules\Hmo\Services\HmoMatcher;
use App\Modules\Hmo\Services\HmoMemberships;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Modules\Notifications\Realtime\ChannelAuthorizer;
use App\Modules\Payments\Services\ClinicPaymentLists;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Modules\Payments\Services\PaymentReader;
use App\Modules\Payouts\Http\Controllers\MyEarningsController;
use App\Modules\Payouts\Policies\PayoutPolicy;
use App\Modules\Payouts\Services\PayoutReader;
use App\Modules\Presence\Services\PresenceAccess;
use App\Modules\Rbac\Providers\RbacServiceProvider;
use App\Modules\Reporting\Services\ReportScope;
use App\Modules\Scheduling\Http\Controllers\HoldsController;
use App\Modules\Scheduling\Services\BookingPolicyAccess;
use App\Modules\Scheduling\Services\ScheduleAccess;
use App\Modules\WalkIns\Http\Controllers\WalkInsController;
use App\Modules\WalkIns\Services\JoinPreview;
use App\Modules\WalkIns\Services\WalkInAccess;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/*
 * Two guards. First: `can:<permission>` only says a role holds the permission, not for whom. Where config/rbac.php grants it to any role below G, the route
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
        'GET api/v1/admin/clinic-discounts' => ClinicPaymentLists::class,
        'GET api/v1/doctors/me/earnings' => MyEarningsController::class,
        'GET api/v1/doctors/me/payouts' => MyEarningsController::class,
        'GET api/v1/admin/payouts' => PayoutReader::class,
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

/** Second guard: nothing in the middleware says who may reach which record, so each route says where that is decided. */
const OWN_RECORDS = 'own records';

/** @return array<string, string> "METHOD uri" => the class that narrows it, or OWN_RECORDS (the query starts from the signed-in account) */
function narrowed_in_code(): array
{
    return [
        // The signed-in account and what hangs off it: profile, family links, notifications, devices, sessions.
        'GET api/v1/patients/me' => OWN_RECORDS,
        'PATCH api/v1/patients/me' => OWN_RECORDS,
        'GET api/v1/patients/me/dependents' => OWN_RECORDS,
        'POST api/v1/patients/me/dependents' => OWN_RECORDS,
        'GET api/v1/patients/me/dependents/{dependentId}' => OWN_RECORDS,
        'PATCH api/v1/patients/me/dependents/{dependentId}' => OWN_RECORDS,
        'DELETE api/v1/patients/me/dependents/{dependentId}' => OWN_RECORDS,
        'GET api/v1/notifications/preferences' => OWN_RECORDS,
        'PUT api/v1/notifications/preferences' => OWN_RECORDS,
        'GET api/v1/notifications' => OWN_RECORDS,
        'GET api/v1/notifications/unread-count' => OWN_RECORDS,
        'POST api/v1/notifications/read-all' => OWN_RECORDS,
        'POST api/v1/notifications/{notificationId}/read' => OWN_RECORDS,
        'POST api/v1/notifications/device-tokens' => OWN_RECORDS,
        'DELETE api/v1/notifications/device-tokens' => OWN_RECORDS,
        'POST api/v1/auth/logout' => OWN_RECORDS,
        'POST api/v1/auth/mfa/totp/setup' => OWN_RECORDS,
        'POST api/v1/auth/mfa/totp/confirm' => OWN_RECORDS,
        'GET api/v1/auth/me' => OWN_RECORDS,
        'GET api/v1/auth/devices' => OWN_RECORDS,
        'DELETE api/v1/auth/devices/{deviceId}' => OWN_RECORDS,
        'POST api/v1/auth/mfa/step-up' => OWN_RECORDS,
        'POST api/v1/auth/mfa/recovery-codes' => OWN_RECORDS,
        'POST api/v1/auth/verify-email' => OWN_RECORDS,
        'POST api/v1/auth/verify-mobile' => OWN_RECORDS,
        'POST api/v1/auth/contact/otp' => OWN_RECORDS,
        'PUT api/v1/auth/contact' => OWN_RECORDS,
        'POST api/v1/auth/change-password' => OWN_RECORDS,
        'POST api/v1/auth/account/deletion-request' => OWN_RECORDS,
        // The signed-in doctor's own profile, documents, services, assignments, presence and holds; the caller's own clinic list.
        'GET api/v1/me/clinics' => OWN_RECORDS,
        'GET api/v1/doctors/me/assignments' => OWN_RECORDS,
        'POST api/v1/doctors/me/assignments/{assignmentId}/accept' => OWN_RECORDS,
        'POST api/v1/doctors/me/assignments/{assignmentId}/end' => OWN_RECORDS,
        'POST api/v1/doctors' => OWN_RECORDS,
        'GET api/v1/doctors/me' => OWN_RECORDS,
        'PATCH api/v1/doctors/me' => OWN_RECORDS,
        'POST api/v1/doctors/me/submit-for-review' => OWN_RECORDS,
        'GET api/v1/doctors/me/services' => OWN_RECORDS,
        'POST api/v1/doctors/me/services' => OWN_RECORDS,
        'PATCH api/v1/doctors/me/services/{serviceId}' => OWN_RECORDS,
        'DELETE api/v1/doctors/me/services/{serviceId}' => OWN_RECORDS,
        'GET api/v1/doctors/me/credentials' => OWN_RECORDS,
        'POST api/v1/doctors/me/credentials' => OWN_RECORDS,
        'DELETE api/v1/doctors/me/credentials/{credentialId}' => OWN_RECORDS,
        'GET api/v1/doctors/me/credentials/{credentialId}/download-url' => OWN_RECORDS,
        'GET api/v1/doctors/me/service-modes' => OWN_RECORDS,
        'PUT api/v1/doctors/me/services/{serviceId}/mode' => OWN_RECORDS,
        'GET api/v1/presence/me' => OWN_RECORDS,
        'GET api/v1/me/clinic-invitations' => OWN_RECORDS,
        'POST api/v1/me/clinic-invitations/{invitationId}/accept' => OWN_RECORDS,
        'POST api/v1/me/clinic-invitations/{invitationId}/decline' => OWN_RECORDS,
        'GET api/v1/presence/me/day' => OWN_RECORDS,
        'DELETE api/v1/availability/holds/{reservationId}' => OWN_RECORDS,
        // Clinic console: the clinic or location in the request is checked against the caller's memberships.
        'GET api/v1/clinics/{clinicId}/management' => ClinicGuard::class,
        'PATCH api/v1/clinics/{clinicId}' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/locations' => ClinicGuard::class,
        'PATCH api/v1/clinics/{clinicId}/locations/{locationId}' => ClinicGuard::class,
        'PUT api/v1/clinics/{clinicId}/locations/{locationId}/operating-hours' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/locations/{locationId}/services' => ClinicGuard::class,
        'PATCH api/v1/clinics/{clinicId}/locations/{locationId}/services/{serviceId}' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/holidays' => ClinicGuard::class,
        'DELETE api/v1/clinics/{clinicId}/holidays/{holidayId}' => ClinicGuard::class,
        'GET api/v1/clinics/{clinicId}/doctor-assignments' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/doctors' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/doctor-assignments/{assignmentId}/end' => ClinicGuard::class,
        'GET api/v1/clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy' => ClinicGuard::class,
        'PATCH api/v1/clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy' => ClinicGuard::class,
        'POST api/v1/clinics/{clinicId}/members' => ClinicGuard::class,
        'DELETE api/v1/clinics/{clinicId}/members/{memberId}' => ClinicGuard::class,
        'GET api/v1/clinics/{clinicId}/member-invitations' => ClinicGuard::class,
        'DELETE api/v1/clinics/{clinicId}/member-invitations/{invitationId}' => ClinicGuard::class,
        'GET api/v1/clinics/{clinicId}/booking-policies' => BookingPolicyAccess::class,
        'GET api/v1/clinics/{clinicId}/booking-policies/history' => BookingPolicyAccess::class,
        'PUT api/v1/clinics/{clinicId}/booking-policies' => BookingPolicyAccess::class,
        'POST api/v1/clinics/{clinicId}/booking-policies/example' => BookingPolicyAccess::class,
        'GET api/v1/clinics/{clinicId}/service-modes' => ClinicAccess::class,
        'PUT api/v1/clinics/{clinicId}/services/{serviceId}/mode' => ClinicAccess::class,
        'GET api/v1/schedules' => ScheduleAccess::class,
        'POST api/v1/schedules' => ScheduleAccess::class,
        'GET api/v1/schedules/{scheduleId}' => ScheduleAccess::class,
        'PATCH api/v1/schedules/{scheduleId}' => ScheduleAccess::class,
        'DELETE api/v1/schedules/{scheduleId}' => ScheduleAccess::class,
        'GET api/v1/schedule-exceptions' => ScheduleAccess::class,
        'POST api/v1/schedule-exceptions' => ScheduleAccess::class,
        'DELETE api/v1/schedule-exceptions/{exceptionId}' => ScheduleAccess::class,
        // The patient must be the caller or an authorized dependant.
        'POST api/v1/availability/holds' => HoldsController::class,
        'GET api/v1/presence/check-out/preview' => PresenceAccess::class,
        'POST api/v1/presence/check-in' => PresenceAccess::class,
        'POST api/v1/presence/break/start' => PresenceAccess::class,
        'POST api/v1/presence/break/end' => PresenceAccess::class,
        'POST api/v1/presence/unavailable' => PresenceAccess::class,
        'POST api/v1/presence/available' => PresenceAccess::class,
        'POST api/v1/presence/check-out' => PresenceAccess::class,
        'GET api/v1/consultations' => ConsultationScope::class,
        'GET api/v1/consultations/{id}' => ConsultationScope::class,
        'POST api/v1/consultations/{id}/start' => ConsultationPolicy::class,
        'POST api/v1/consultations/{id}/end' => ConsultationPolicy::class,
        'POST api/v1/consultations/{id}/interrupt' => ConsultationPolicy::class,
        'POST api/v1/consultations/{id}/resume' => ConsultationPolicy::class,
        'POST api/v1/walk-ins/{id}/complete' => ConsultationPolicy::class,
        'POST api/v1/walk-ins' => WalkInsController::class,
        'GET api/v1/walk-ins/queue' => WalkInAccess::class,
        'POST api/v1/walk-ins/search' => WalkInAccess::class,
        'GET api/v1/walk-ins/{id}' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/arrive' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/cancel' => WalkInAccess::class,
        'POST api/v1/walk-ins/queues/{id}/call-next' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/call' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/recall' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/skip' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/no-show' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/return' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/priority' => WalkInAccess::class,
        'POST api/v1/walk-ins/queues/{id}/pause' => WalkInAccess::class,
        'POST api/v1/walk-ins/queues/{id}/open' => WalkInAccess::class,
        'POST api/v1/walk-ins/queues/{id}/close' => WalkInAccess::class,
        'POST api/v1/walk-ins/{id}/transfer' => WalkInAccess::class,
        // A listed service's queue state and the caller's own eligibility; no other person's record is in the answer.
        'GET api/v1/walk-ins/join-preview' => JoinPreview::class,
        'GET api/v1/availability/holds/{reservationId}/terms' => AppointmentAccess::class,
        'GET api/v1/appointments' => AppointmentAccess::class,
        'GET api/v1/appointments/awaiting-answer' => AwaitingAnswers::class,
        'GET api/v1/appointments/{id}' => AppointmentAccess::class,
        'POST api/v1/appointments' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/cancel' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/reschedule' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/reschedule-proposals' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/reschedule-proposals/{proposalId}/accept' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/reschedule-proposals/{proposalId}/decline' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/reschedule-proposals/{proposalId}/withdraw' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/approve' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/fee-waiver' => ClinicAccess::class,
        'POST api/v1/appointments/{id}/decline' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/check-in' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/complete' => AppointmentAccess::class,
        'POST api/v1/appointments/{id}/no-show' => AppointmentAccess::class,
        'POST api/v1/payments' => PaymentCheckout::class,
        'POST api/v1/payments/{id}/cancel' => PaymentCheckout::class,
        'GET api/v1/payments/latest' => PaymentReader::class,
        'GET api/v1/payments/{id}' => PaymentReader::class,
        'GET api/v1/appointments/{id}/payment' => PaymentReader::class,
        'POST api/v1/appointments/{id}/clinic-payment' => ClinicPaymentRecords::class,
        'POST api/v1/appointments/{id}/lawful-discount' => ClinicPaymentRecords::class,
        'POST api/v1/hmos/coverage-checks/{id}/self-pay-consent' => CoverageDecisions::class,
        'POST api/v1/broadcasting/auth' => ChannelAuthorizer::class,
        // Named gates: SUPER_ADMIN only, defined in the provider.
        'GET api/v1/admin/role-grant-requests' => RbacServiceProvider::class,
        'GET api/v1/admin/role-grant-requests/{id}' => RbacServiceProvider::class,
        'POST api/v1/admin/role-grant-requests' => RbacServiceProvider::class,
        'POST api/v1/admin/role-grant-requests/{id}/approve' => RbacServiceProvider::class,
        'POST api/v1/admin/role-grant-requests/{id}/reject' => RbacServiceProvider::class,
        'POST api/v1/admin/role-grant-requests/{id}/cancel' => RbacServiceProvider::class,
        'POST api/v1/admin/users/{userId}/mfa-reset' => RbacServiceProvider::class,
    ];
}

/** @return array<string, string> "METHOD uri" => the permission, for every route guarded by a permission some role holds below G */
function scoped_permission_routes(): array
{
    $below = [];
    foreach ((array) config('rbac.grants') as $grants) {
        $below += array_filter($grants, fn (string $scope) => $scope !== 'G');
    }

    $found = [];
    foreach (signed_in_routes() as $name => $middleware) {
        foreach (permission_checks($middleware) as $permission) {
            if (isset($below[$permission])) {
                $found[$name] = $permission;
            }
        }
    }

    return $found;
}

/** @return array<string, list<string>> "METHOD uri" => resolved middleware (aliases become classes), for every route behind `auth` */
function signed_in_routes(): array
{
    $router = app('router');
    $routes = [];
    foreach ($router->getRoutes() as $route) {
        /** @var Route $route */
        $middleware = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
        if (array_any($middleware, fn (string $m) => str_starts_with($m, Authenticate::class))) {
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $routes["{$method} {$route->uri()}"] = $middleware;
            }
        }
    }

    return $routes;
}

/**
 * What `can:`, `Authorize::using()` and `hmo.permission:` (`can:` that also audits the refusal) ask for. Gate names count only when
 * they are permissions in config/rbac.php: a named gate may check anything, so its route is listed in `narrowed_in_code()`.
 *
 * @param  list<string>  $middleware
 * @return list<string>
 */
function permission_checks(array $middleware): array
{
    $pattern = '/^(?:'.preg_quote(Authorize::class, '/').'|'.preg_quote(RequireHmoPermission::class, '/').'):([^,]+)/';
    $asked = [];
    foreach ($middleware as $entry) {
        if (preg_match($pattern, $entry, $m) === 1 && in_array($m[1], (array) config('rbac.permissions'), true)) {
            $asked[] = $m[1];
        }
    }

    return $asked;
}

/** @return list<string> signed-in routes that no permission middleware guards */
function routes_without_permission_middleware(): array
{
    return array_keys(array_filter(signed_in_routes(), fn (array $middleware) => permission_checks($middleware) === []));
}

it('names who narrows every signed-in route without a permission middleware', function () {
    $found = routes_without_permission_middleware();
    $listed = narrowed_in_code();

    expect(array_values(array_diff($found, array_keys($listed))))->toBe([])
        ->and(array_values(array_diff(array_keys($listed), $found)))->toBe([])
        ->and(array_values(array_filter($listed, fn (string $by) => $by !== OWN_RECORDS && ! class_exists($by) && ! interface_exists($by))))->toBe([]);
});

it('names the narrowing class for every route whose permission some role holds below G', function () {
    $found = scoped_permission_routes();

    // Both ways: an unlisted route fails, and so does a listed one that is gone.
    expect(array_values(array_diff(array_keys($found), array_keys(narrowed_routes()))))->toBe([])
        ->and(array_values(array_diff(array_keys(narrowed_routes()), array_keys($found))))->toBe([])
        ->and(array_values(array_filter(narrowed_routes(), fn (string $class) => ! class_exists($class))))->toBe([]);
});

it('sees a limited permission named through the Authorize class, not only through `can:`', function () {
    Router::middleware(['auth:sanctum', Authorize::using('users.view')])->get('api/v1/fake/authorize-class', fn () => 'x');

    expect(array_keys(scoped_permission_routes()))->toContain('GET api/v1/fake/authorize-class');
});

it('asks who narrows a signed-in route that has no permission middleware', function () {
    Router::middleware('auth:sanctum')->get('api/v1/fake/checks-in-code', fn () => 'x');
    Router::middleware(['auth:sanctum', 'can:some-named-gate'])->get('api/v1/fake/named-gate', fn () => 'x');

    expect(routes_without_permission_middleware())->toContain('GET api/v1/fake/checks-in-code', 'GET api/v1/fake/named-gate');
});
