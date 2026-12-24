<?php

use App\Modules\Scheduling\Services\SchedulingPolicies;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Booking fees increment 2 (docs/decisions/booking-fees-design.md sections 5 and 7): the booking settings of a policy row, and how they
 * resolve over service mode, doctor, clinic location and platform. Nothing reads them yet.
 */

const NO_BOOKING_RULES = [
    'approval_mode' => null, 'pay_at_clinic' => null, 'desk_methods' => null, 'cancellation_rule' => null,
    'reservation_fee_type' => null, 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => null, 'reservation_fee_deductible' => null,
    'followup_rule' => null, 'followup_basis_points' => null, 'followup_applies_to' => null, 'followup_scope' => null, 'followup_window_days' => null,
    'free_cancellation_hours' => null,
];

beforeEach(function () {
    $this->seed(SchedulingPolicySeeder::class);
    $this->doctor = (string) Str::uuid7();
    [$this->location, $this->mode] = [(string) Str::uuid7(), (string) Str::uuid7()];
});

/** A policy row at one level; the platform's is the seeded one. */
function booking_row(string $scope, ?string $id, array $values, string $from = '2026-01-01 00:00:00+00', ?string $until = null): void
{
    if ($scope === 'PLATFORM') {
        DB::table('scheduling_policies')->where('scope_type', 'PLATFORM')->update($values);

        return;
    }
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => $scope, 'scope_id' => $id, 'effective_from' => $from, 'effective_until' => $until, ...$values]);
}

function booking_rules(?string $location = null, ?string $mode = null, ?string $doctor = null): array
{
    return app(SchedulingPolicies::class)->bookingRules($doctor ?? test()->doctor, $location ?? test()->location, $mode ?? test()->mode);
}

it('sets nothing for the rows that exist today', function () {
    booking_row('CLINIC_LOCATION', $this->location, ['free_cancellation_hours' => 12]);

    expect(booking_rules())->toBe(NO_BOOKING_RULES);
});

it('reads every setting from each level', function (string $scope) {
    $id = ['PLATFORM' => null, 'CLINIC_LOCATION' => $this->location, 'DOCTOR' => $this->doctor, 'SERVICE_MODE' => $this->mode][$scope];
    booking_row($scope, $id, [
        'approval_mode' => 'MANUAL', 'pay_at_clinic' => false, 'desk_methods' => '{CASH,BANK_TRANSFER}', 'cancellation_rule' => 'NON_REFUNDABLE',
        'reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => true,
        'followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC', 'followup_window_days' => 30,
    ]);

    expect(booking_rules())->toBe([
        'approval_mode' => 'MANUAL', 'pay_at_clinic' => false, 'desk_methods' => ['CASH', 'BANK_TRANSFER'], 'cancellation_rule' => 'NON_REFUNDABLE',
        'reservation_fee_type' => 'PERCENT', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => true,
        'followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC', 'followup_window_days' => 30, 'free_cancellation_hours' => null,
    ]);
})->with(['PLATFORM', 'CLINIC_LOCATION', 'DOCTOR', 'SERVICE_MODE']);

it('takes a single setting from the most specific level that sets it', function () {
    booking_row('PLATFORM', null, ['approval_mode' => 'AUTO', 'pay_at_clinic' => true, 'cancellation_rule' => 'FREE', 'desk_methods' => '{CASH}']);
    booking_row('CLINIC_LOCATION', $this->location, ['approval_mode' => 'MANUAL', 'desk_methods' => '{CARD}']);
    booking_row('DOCTOR', $this->doctor, ['pay_at_clinic' => false]);
    booking_row('SERVICE_MODE', $this->mode, ['approval_mode' => 'AUTO']);

    expect(booking_rules())->toBe([...NO_BOOKING_RULES, 'approval_mode' => 'AUTO', 'pay_at_clinic' => false, 'desk_methods' => ['CARD'], 'cancellation_rule' => 'FREE']);
});

it('never mixes the reservation fee of two levels', function (array $specific, array $expected) {
    booking_row('CLINIC_LOCATION', $this->location, ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => false]);
    booking_row('SERVICE_MODE', $this->mode, $specific);

    expect(array_slice(booking_rules(), 4, 4))->toBe($expected);
})->with([
    'a fixed fee replaces type, amount and deductibility' => [
        ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true],
        ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_basis_points' => null, 'reservation_fee_deductible' => true],
    ],
    'no fee takes nothing from below' => [
        ['reservation_fee_type' => 'NONE'],
        ['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => null, 'reservation_fee_deductible' => null],
    ],
    'a row without a fee inherits the whole group' => [
        ['approval_mode' => 'MANUAL'],
        ['reservation_fee_type' => 'PERCENT', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => false],
    ],
]);

it('takes the follow-up rule whole, so an empty period means any earlier visit and is not inherited', function () {
    booking_row('CLINIC_LOCATION', $this->location, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC', 'followup_window_days' => 30]);
    booking_row('SERVICE_MODE', $this->mode, ['followup_rule' => 'WAIVED', 'followup_applies_to' => 'FOLLOW_UP_SERVICES', 'followup_scope' => 'DOCTOR']);

    expect(array_slice(booking_rules(), 8, 5))->toBe([
        'followup_rule' => 'WAIVED', 'followup_basis_points' => null, 'followup_applies_to' => 'FOLLOW_UP_SERVICES', 'followup_scope' => 'DOCTOR', 'followup_window_days' => null,
    ]);
});

it('ignores a row that has ended or has not started', function () {
    booking_row('CLINIC_LOCATION', $this->location, ['approval_mode' => 'MANUAL'], '2026-01-01 00:00:00+00', now()->subDay()->toIso8601String());
    booking_row('SERVICE_MODE', $this->mode, ['pay_at_clinic' => false], now()->addDay()->toIso8601String());

    expect(booking_rules())->toBe(NO_BOOKING_RULES);
});

it('never lets the rows of one clinic reach another', function () {
    [$otherLocation, $otherMode] = [(string) Str::uuid7(), (string) Str::uuid7()];
    booking_row('CLINIC_LOCATION', $this->location, ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true, 'approval_mode' => 'MANUAL']);
    booking_row('SERVICE_MODE', $this->mode, ['pay_at_clinic' => false, 'followup_rule' => 'STANDARD']);

    // The same doctor at the other clinic, with the service mode they have there.
    expect(booking_rules($otherLocation, $otherMode))->toBe(NO_BOOKING_RULES)
        ->and(booking_rules()['approval_mode'])->toBe('MANUAL');

    booking_row('CLINIC_LOCATION', $otherLocation, ['approval_mode' => 'AUTO']);
    expect(booking_rules($otherLocation, $otherMode))->toBe([...NO_BOOKING_RULES, 'approval_mode' => 'AUTO'])
        ->and(booking_rules())->toMatchArray(['approval_mode' => 'MANUAL', 'pay_at_clinic' => false, 'reservation_fee_amount' => 20000]);
});

it('leaves the scheduling rules that bookings use today as they were', function () {
    $before = app(SchedulingPolicies::class)->resolve($this->doctor, $this->location, $this->mode);
    booking_row('SERVICE_MODE', $this->mode, ['approval_mode' => 'MANUAL', 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 100, 'reservation_fee_deductible' => true]);

    expect(app(SchedulingPolicies::class)->resolve($this->doctor, $this->location, $this->mode))->toBe($before);
});

it('takes the hours of a deadline from the row that sets it, never from another level (review book2 A-2)', function () {
    booking_row('CLINIC_LOCATION', $this->location, ['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 48]);
    booking_row('DOCTOR', $this->doctor, ['free_cancellation_hours' => 2]);

    expect(booking_rules())->toMatchArray(['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 48])
        // What bookings use today still resolves field by field.
        ->and(app(SchedulingPolicies::class)->resolve($this->doctor, $this->location, $this->mode)['free_cancellation_hours'])->toBe(2);

    // Another rule has no hours, whatever a row holds.
    booking_row('SERVICE_MODE', $this->mode, ['cancellation_rule' => 'FREE', 'free_cancellation_hours' => 6]);
    expect(booking_rules())->toMatchArray(['cancellation_rule' => 'FREE', 'free_cancellation_hours' => null]);
});

it('refuses a desk method list that would be read wrongly (review book2 A-1)', function (string $list) {
    expect(fn () => booking_row('CLINIC_LOCATION', $this->location, ['desk_methods' => $list]))->toThrow(QueryException::class, '23514');
})->with([
    'two dimensions' => '{{CASH,CARD},{CARD,CASH}}',
    'not starting at 1' => '[2:3]={CASH,CARD}',
    'empty' => '{}',
]);
