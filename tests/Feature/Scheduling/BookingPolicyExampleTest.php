<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees, example amounts for the clinic's Booking settings screen (HAG-149): what BookingTermsCalculator gives for one scope and a
 * sample consultation fee, with the saved settings or with unsaved ones. Same access rules as the policy API. Nothing is stored.
 */

beforeEach(function () {
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
});

function example_amounts(array $body = [], ?array $headers = null, ?string $clinicId = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/clinics/'.($clinicId ?? test()->clinicId).'/booking-policies/example',
        ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId, 'consultation_fee' => 100000, ...$body], $headers ?? test()->manager);
}

function example_save(array $body, int $version = 0, string $scopeType = 'CLINIC_LOCATION', ?string $scopeId = null): void
{
    app('auth')->forgetGuards();
    test()->putJson('/api/v1/clinics/'.test()->clinicId.'/booking-policies', ['scope_type' => $scopeType, 'scope_id' => $scopeId ?? test()->locationId, 'expected_version' => $version, ...$body],
        [...test()->manager, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();
    test()->travel(1)->seconds();
}

/** A doctor of this clinic with one in-person service mode. */
function example_mode(): string
{
    [, $headers] = verified_doctor();
    assign(test()->clinicId, test()->locationId, test()->manager, $headers);
    app('auth')->forgetGuards();
    $id = test()->postJson('/api/v1/doctors/me/services', in_person(test()->locationId, 65000), $headers)->assertCreated()->json('data.id');
    app('auth')->forgetGuards();

    return test()->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $headers)->assertOk()->json('data.service_mode_id');
}

function example_php(int $amount): array
{
    return ['amount' => $amount, 'currency' => 'PHP'];
}

function example_option(string $choice, int $online, int $atClinic): array
{
    return ['choice' => $choice, 'online_due' => example_php($online), 'at_clinic_due' => example_php($atClinic)];
}

const FIXED_200 = ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true];

it('gives a clinic with no settings no fee and both ways to pay, while the switch is off', function () {
    example_amounts()->assertOk()->assertExactJson(['success' => true, 'meta' => [], 'message' => null, 'data' => [
        'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'source' => 'SAVED', 'settings_enabled' => false,
        'consultation_fee' => example_php(100000), 'reservation_fee' => example_php(0), 'reservation_fee_reduction' => example_php(0),
        'reservation_fee_deductible' => true, 'total_due' => example_php(100000),
        'payment_options' => [example_option('CLINIC', 0, 100000), example_option('FULL_ONLINE', 100000, 0)],
    ]]);
});

it('uses the saved settings, and says when bookings use them', function () {
    example_save(FIXED_200);

    example_amounts()->assertOk()->assertJsonPath('data.source', 'SAVED')->assertJsonPath('data.settings_enabled', false)
        ->assertJsonPath('data.reservation_fee', example_php(20000))
        ->assertJsonPath('data.payment_options', [example_option('RESERVATION_FEE', 20000, 80000), example_option('FULL_ONLINE', 100000, 0)]);

    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    example_amounts()->assertOk()->assertJsonPath('data.settings_enabled', true);
});

it('uses unsaved settings from the form instead of the saved ones, and stores nothing', function () {
    example_save(FIXED_200);
    $counts = fn () => [DB::table('scheduling_policies')->count(), DB::table('audit_logs')->count(), DB::table('appointment_terms')->count()];
    $before = $counts();

    example_amounts(['consultation_fee' => 99999, 'settings' => ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => true, 'pay_at_clinic' => false]])
        ->assertOk()->assertJsonPath('data.source', 'PROPOSED')->assertJsonPath('data.reservation_fee', example_php(19999))
        ->assertJsonPath('data.payment_options', [example_option('FULL_ONLINE', 99999, 0)]);
    // An empty form is "nothing set here": the saved fee of this scope does not leak into it.
    example_amounts(['settings' => []])->assertOk()->assertJsonPath('data.source', 'PROPOSED')->assertJsonPath('data.reservation_fee', example_php(0));

    expect($counts())->toBe($before);
});

it('shows what a qualifying follow-up would pay', function () {
    example_save([...FIXED_200, 'followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC']);

    example_amounts()->assertOk()->assertJsonPath('data.reservation_fee', example_php(20000));
    example_amounts(['follow_up' => true])->assertOk()->assertJsonPath('data.reservation_fee', example_php(10000))
        ->assertJsonPath('data.reservation_fee_reduction', example_php(10000));
});

it('gives a service mode its location\'s settings where it sets none, saved or proposed', function () {
    $mode = example_mode();
    example_save(FIXED_200);
    $scope = ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode];

    example_amounts($scope)->assertOk()->assertJsonPath('data.scope_type', 'SERVICE_MODE')->assertJsonPath('data.reservation_fee', example_php(20000));
    example_amounts([...$scope, 'settings' => ['pay_at_clinic' => false]])->assertOk()->assertJsonPath('data.reservation_fee', example_php(20000))
        ->assertJsonPath('data.payment_options', [example_option('FULL_ONLINE', 100000, 0)]);
    example_amounts([...$scope, 'settings' => ['reservation_fee_type' => 'NONE']])->assertOk()->assertJsonPath('data.reservation_fee', example_php(0));
});

it('shows no fee for a saved fee on top of the consultation fee, as the terms of a booking do', function () {
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'effective_from' => '2026-01-01 00:00:00+00',
        'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => false]);

    example_amounts()->assertOk()->assertJsonPath('data.reservation_fee', example_php(0))->assertJsonPath('data.total_due', example_php(100000));
});

it('takes the sample fee and the settings within the limits the API has', function (array $body, string $field) {
    example_amounts($body)->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'no fee' => [['consultation_fee' => null], 'consultation_fee'],
    'a negative fee' => [['consultation_fee' => -1], 'consultation_fee'],
    'above the fee limit' => [['consultation_fee' => 100000001], 'consultation_fee'],
    'a fraction' => [['consultation_fee' => 10.5], 'consultation_fee'],
    'a fixed fee without an amount' => [['settings' => ['reservation_fee_type' => 'FIXED', 'reservation_fee_deductible' => true]], 'settings.reservation_fee_amount'],
    'a fee on top' => [['settings' => [...FIXED_200, 'reservation_fee_deductible' => false]], 'settings.reservation_fee_deductible'],
    'over 100 percent' => [['settings' => ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 10001, 'reservation_fee_deductible' => true]], 'settings.reservation_fee_basis_points'],
    'hours while the switch is off' => [['settings' => ['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 48]], 'settings.free_cancellation_hours'],
    'an unknown setting' => [['settings' => ['refund_percent' => 10]], 'settings.refund_percent'],
    'an unknown key' => [['expected_version' => 1], 'expected_version'],
    'a doctor scope' => [['scope_type' => 'DOCTOR'], 'scope_type'],
]);

it('lets only who may manage the booking settings of that location ask', function () {
    [$otherClinic, $otherLocation, $otherManager] = clinic_with_manager('Reyes Clinic');
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff);
    $second = add_location($this->clinicId, $this->manager);
    [, $limited] = clinic_member($this->clinicId, Role::ClinicManager, $second);

    example_amounts(headers: [])->assertUnauthorized();
    example_amounts(headers: $otherManager)->assertNotFound();
    example_amounts(headers: $staff)->assertForbidden();
    example_amounts(headers: $limited)->assertForbidden();
    // Another clinic's location or mode under this clinic.
    example_amounts(['scope_id' => $otherLocation])->assertNotFound();
    example_amounts(['scope_type' => 'SERVICE_MODE', 'scope_id' => (string) Str::uuid7()])->assertNotFound();
    example_amounts(headers: bearer(enroll_mfa(account(Role::SuperAdmin))[2]))->assertNotFound();
});
