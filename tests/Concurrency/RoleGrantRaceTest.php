<?php

use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Exceptions\RoleCombinationNotAllowed;
use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Services\RoleGrantRequests;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Role grant races on real parallel database sessions with committed data (CLAUDE.md §28.4, HAG-87). A request row is locked for every
 * decision, so two decisions made at the same moment cannot both win: one grant, one audit row, one outcome.
 */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    $this->a = account(Role::SuperAdmin);
    $this->b = account(Role::SuperAdmin);
    $this->c = account(Role::SuperAdmin);
    $this->target = account(Role::SupportAgent);
    $this->id = app(RoleGrantRequests::class)->request($this->a, $this->target->id, Role::FinanceOfficer, 'Joins the finance team')->id;
});

afterEach(fn () => fresh_test_database());

it('grants once when two SUPER_ADMINs approve at the same moment', function () {
    $id = $this->id;
    [$b, $c] = [$this->b, $this->c];
    $approve = fn (User $who) => function () use ($id, $who) {
        app(RoleGrantRequests::class)->approve($id, $who, null);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$approve($b), $approve($c)]));
    sort($outcomes);

    expect($outcomes)->toBe([RoleGrantRefused::class, 'ok'])
        ->and(DB::table('role_grant_requests')->where('id', $id)->value('status'))->toBe('APPROVED')
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_grant_approved')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_assigned')->where('subject_id', $this->target->id)->whereRaw("changes::jsonb->>'role' = 'FINANCE_OFFICER'")->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'rbac.role_grant_approved')->count())->toBe(1)
        ->and($this->target->fresh()->hasRole('FINANCE_OFFICER'))->toBeTrue();
});

it('lets exactly one of an approval and a cancel win, and never grants after a cancel', function () {
    $id = $this->id;
    [$a, $b] = [$this->a, $this->b];

    $outcomes = wi_outcomes(wi_race([
        function () use ($id, $b) {
            app(RoleGrantRequests::class)->approve($id, $b, null);

            return true;
        },
        function () use ($id, $a) {
            app(RoleGrantRequests::class)->cancel($id, $a, 'Asked too early');

            return true;
        },
    ]));
    sort($outcomes);

    $status = DB::table('role_grant_requests')->where('id', $id)->value('status');
    expect($outcomes)->toBe([RoleGrantRefused::class, 'ok'])->and($status)->toBeIn(['APPROVED', 'CANCELLED'])
        ->and($this->target->fresh()->hasRole('FINANCE_OFFICER'))->toBe($status === 'APPROVED');
});

it('does not open two requests for one account when two SUPER_ADMINs ask together', function () {
    $second = account(Role::Moderator);
    [$a, $b] = [$this->a, $this->b];
    $ask = fn (User $who) => function () use ($who, $second) {
        app(RoleGrantRequests::class)->request($who, $second->id, Role::FinanceOfficer, 'Joins the finance team');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$ask($a), $ask($b)]));
    sort($outcomes);

    expect($outcomes)->toBe([RoleGrantRefused::class, 'ok'])->and(DB::table('role_grant_requests')->where('target_user_id', $second->id)->where('status', 'PENDING')->count())->toBe(1);
});

it('does not deadlock when an approval and a new request for the same person meet at the expiry instant (L-1)', function () {
    // Both paths lock the grantee's user row first, then request rows. Run it a few times: a deadlock would surface as a QueryException.
    $this->travelTo(CarbonImmutable::parse(DB::table('role_grant_requests')->where('id', $this->id)->value('expires_at')));
    [$a, $b, $target, $id] = [$this->a, $this->b, $this->target, $this->id];

    $outcomes = wi_outcomes(wi_race([
        function () use ($id, $b) {
            app(RoleGrantRequests::class)->approve($id, $b, null);

            return true;
        },
        function () use ($a, $target) {
            app(RoleGrantRequests::class)->request($a, $target->id, Role::FinanceOfficer, 'Asking again after expiry');

            return true;
        },
    ]));

    expect($outcomes[0])->toBe(RoleGrantRefused::class)->and($outcomes[1])->toBe('ok')
        ->and(DB::table('role_grant_requests')->where('id', $id)->value('status'))->toBe('EXPIRED')
        ->and(DB::table('role_grant_requests')->where('target_user_id', $target->id)->where('status', 'PENDING')->count())->toBe(1)
        ->and($target->fresh()->hasRole('FINANCE_OFFICER'))->toBeFalse();
});

it('never lets one account end up with SUPER_ADMIN and FINANCE_OFFICER when both grants are approved at the same moment (M-2)', function () {
    $super = app(RoleGrantRequests::class)->request($this->a, $this->target->id, Role::SuperAdmin, 'Promote as well')->id;
    [$id, $b, $c] = [$this->id, $this->b, $this->c];

    $outcomes = wi_outcomes(wi_race([
        function () use ($id, $b) {
            app(RoleGrantRequests::class)->approve($id, $b, null);

            return true;
        },
        function () use ($super, $c) {
            app(RoleGrantRequests::class)->approve($super, $c, null);

            return true;
        },
    ]));
    sort($outcomes);

    $roles = $this->target->fresh()->getRoleNames()->all();
    expect($outcomes)->toBe([RoleCombinationNotAllowed::class, 'ok'])
        ->and(in_array('SUPER_ADMIN', $roles, true) && in_array('FINANCE_OFFICER', $roles, true))->toBeFalse()
        ->and(DB::table('role_grant_requests')->where('status', 'APPROVED')->count())->toBe(1);
});
