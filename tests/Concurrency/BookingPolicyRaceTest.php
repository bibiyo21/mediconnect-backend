<?php

use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Exceptions\BookingPolicyConflict;
use App\Modules\Scheduling\Services\BookingPolicies;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two people saving the same booking settings at once, on real parallel database sessions (booking fees increment 4). An advisory lock per
 * scope serialises them: one wins, the other is told its version is old, also for the first row of a scope, where there is no row to lock.
 */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    $this->manager = account(Role::ClinicManager);
});

afterEach(fn () => fresh_test_database());

it('lets one of two writers of the same version win', function () {
    [$actor, $location, $clinic] = [$this->manager, (string) Str::uuid7(), (string) Str::uuid7()];
    $write = fn (string $mode) => function () use ($mode, $actor, $location, $clinic) {
        app(BookingPolicies::class)->write('CLINIC_LOCATION', $location, 0, ['approval_mode' => $mode], $clinic, $actor->id);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$write('AUTO'), $write('MANUAL')]));
    sort($outcomes);

    expect($outcomes)->toBe([BookingPolicyConflict::class, 'ok'])
        ->and(DB::table('scheduling_policies')->where('scope_id', $location)->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'booking_policy.changed')->count())->toBe(1);
});
