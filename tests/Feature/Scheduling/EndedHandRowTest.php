<?php

use App\Modules\Scheduling\Services\SchedulingPolicies;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/* review book5 A-1: a hand-made row that has ended does not hide an older row that is still in force, in the list or in a save. */

it('keeps the open row\'s settings once a newer hand-made row has ended', function () {
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$clinicId, $locationId, $manager] = clinic_with_manager();
    $row = fn (array $values) => DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $locationId, ...$values]);
    $row(['effective_from' => '2026-01-01 00:00:00+00', 'reservation_hold_minutes' => 3, 'max_advance_booking_days' => 5, 'approval_mode' => 'MANUAL']);
    $row(['effective_from' => '2026-02-01 00:00:00+00', 'effective_until' => '2026-02-08 00:00:00+00', 'reservation_hold_minutes' => 15]);
    $resolve = fn () => app(SchedulingPolicies::class)->resolve((string) Str::uuid7(), $locationId, at: now()->addMinute());
    $before = $resolve();
    $url = "/api/v1/clinics/{$clinicId}/booking-policies";

    $this->getJson($url, $manager)->assertOk()->assertJsonPath('data.0.settings.approval_mode', 'MANUAL')->assertJsonPath('data.0.version', 2);
    app('auth')->forgetGuards();
    $this->putJson($url, ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => $locationId, 'expected_version' => 2, 'approval_mode' => 'MANUAL', 'pay_at_clinic' => true],
        [...$manager, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('data.version', 3);

    expect($before['reservation_hold_minutes'])->toBe(3)->and($resolve())->toBe($before)
        ->and(app(SchedulingPolicies::class)->bookingRules((string) Str::uuid7(), $locationId, at: now()->addMinute())['approval_mode'])->toBe('MANUAL');
});
