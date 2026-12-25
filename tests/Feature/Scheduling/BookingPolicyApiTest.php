<?php

use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SchedulingPolicies;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 4 (docs/decisions/booking-fees-design.md section 8): a clinic's booking settings. Only the manager of the clinic,
 * only its own location and service-mode rows, every change a new version. Nothing reads the settings yet.
 */

beforeEach(function () {
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
});

function policies_url(?string $clinicId = null, string $path = ''): string
{
    return '/api/v1/clinics/'.($clinicId ?? test()->clinicId).'/booking-policies'.$path;
}

function put_policy(array $headers, array $body = [], ?string $clinicId = null, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->putJson(policies_url($clinicId), ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId, 'expected_version' => 0, ...$body],
        [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function get_policies(array $headers, ?string $clinicId = null, string $path = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson(policies_url($clinicId, $path), $headers);
}

/** A doctor of this clinic with one in-person and one online service mode. @return array{0: string, 1: string} */
function policy_modes(string $licence = '0123456'): array
{
    [$doctor, $headers] = verified_doctor($licence);
    assign(test()->clinicId, test()->locationId, test()->manager, $headers, $licence);
    $mode = function (array $service) use ($headers): string {
        app('auth')->forgetGuards();
        $id = test()->postJson('/api/v1/doctors/me/services', $service, $headers)->assertCreated()->json('data.id');
        app('auth')->forgetGuards();

        return test()->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $headers)->assertOk()->json('data.service_mode_id');
    };

    return [
        $mode(in_person(test()->locationId, 65000)),
        $mode(['consultation_type' => 'ONLINE', 'name' => 'Teleconsultation', 'duration_minutes' => 15, 'fee_amount' => 50000]),
    ];
}

const SOME_SETTINGS = [
    'approval_mode' => 'MANUAL', 'pay_at_clinic' => true, 'desk_methods' => ['CASH', 'CARD'], 'cancellation_rule' => 'NON_REFUNDABLE',
    'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true,
    'followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC', 'followup_window_days' => 30,
];

const UNSET_SETTINGS = [
    'approval_mode' => null, 'pay_at_clinic' => null, 'desk_methods' => null, 'cancellation_rule' => null,
    'reservation_fee_type' => null, 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => null, 'reservation_fee_deductible' => null,
    'followup_rule' => null, 'followup_basis_points' => null, 'followup_applies_to' => null, 'followup_scope' => null, 'followup_window_days' => null,
    'free_cancellation_hours' => null,
];

it('shows each location as not set until a clinic writes it', function () {
    get_policies($this->manager)->assertOk()->assertExactJson(['success' => true, 'meta' => [], 'message' => null, 'data' => [[
        'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'clinic_location_id' => $this->locationId,
        'version' => 0, 'effective_from' => null, 'settings' => UNSET_SETTINGS,
    ]]]);
});

it('adds a version on every change and never edits the earlier one', function () {
    put_policy($this->manager, SOME_SETTINGS)->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.settings', array_replace(UNSET_SETTINGS, SOME_SETTINGS));
    $first = DB::table('scheduling_policies')->where('scope_id', $this->locationId)->sole();

    put_policy($this->manager, ['expected_version' => 1, 'approval_mode' => 'AUTO'])->assertOk()
        ->assertJsonPath('data.version', 2)
        // A PUT replaces the settings: what is not sent is not set.
        ->assertJsonPath('data.settings', array_replace(UNSET_SETTINGS, ['approval_mode' => 'AUTO']));

    $rows = DB::table('scheduling_policies')->where('scope_id', $this->locationId)->orderBy('effective_from')->get();
    expect($rows)->toHaveCount(2)
        ->and((array) $rows[0])->toBe([...(array) $first, 'effective_until' => $rows[1]->effective_from])
        ->and($rows[1]->effective_until)->toBeNull()
        ->and(app(SchedulingPolicies::class)->bookingRules((string) Str::uuid7(), $this->locationId, at: now()->addSeconds(5))['approval_mode'])->toBe('AUTO');
    get_policies($this->manager)->assertOk()->assertJsonPath('data.0.version', 2)->assertJsonPath('data.0.settings.approval_mode', 'AUTO');
});

it('leaves what bookings use today as it was, also the values the row already held', function () {
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'effective_from' => '2026-01-01 00:00:00+00', 'free_cancellation_hours' => 12, 'reservation_hold_minutes' => 15]);
    $doctor = (string) Str::uuid7();
    $resolve = fn () => app(SchedulingPolicies::class)->resolve($doctor, $this->locationId, at: now()->addSeconds(5));
    $before = $resolve();

    // A row with hours already may say DEADLINE; the hours are carried into the new version.
    put_policy($this->manager, ['expected_version' => 1, ...SOME_SETTINGS, 'cancellation_rule' => 'DEADLINE'])->assertOk()->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.settings.free_cancellation_hours', 12);
    expect($resolve())->toBe($before)->and($before['free_cancellation_hours'])->toBe(12);

    // Another rule shows no hours, and the row still holds them for bookings.
    put_policy($this->manager, ['expected_version' => 2, 'cancellation_rule' => 'FREE'])->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', null);
    expect($resolve())->toBe($before);
});

it('lets the clinic set one service mode of its own', function () {
    [$mode] = policy_modes();

    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode, 'approval_mode' => 'MANUAL'])->assertOk()
        ->assertJsonPath('data.scope_type', 'SERVICE_MODE')->assertJsonPath('data.clinic_location_id', $this->locationId)->assertJsonPath('data.version', 1);

    expect(collect(get_policies($this->manager)->assertOk()->json('data'))->map(fn ($row) => [$row['scope_type'], $row['scope_id'], $row['version']])->all())
        ->toBe([['CLINIC_LOCATION', $this->locationId, 0], ['SERVICE_MODE', $mode, 1]]);
});

it('refuses a change made on an old version, so of two writers one wins', function () {
    put_policy($this->manager, ['approval_mode' => 'MANUAL'])->assertOk();

    put_policy($this->manager, ['approval_mode' => 'AUTO'])->assertStatus(409)->assertJsonPath('code', 'CONCURRENT_MODIFICATION');
    put_policy($this->manager, ['expected_version' => 2, 'approval_mode' => 'AUTO'])->assertStatus(409);

    expect(DB::table('scheduling_policies')->where('scope_id', $this->locationId)->pluck('approval_mode')->all())->toBe(['MANUAL']);
});

it('adds no version when nothing changes', function () {
    put_policy($this->manager, SOME_SETTINGS)->assertOk();
    put_policy($this->manager, ['expected_version' => 1, ...SOME_SETTINGS])->assertOk()->assertJsonPath('data.version', 1);

    expect(DB::table('audit_logs')->where('action', 'booking_policy.changed')->count())->toBe(1);
});

it('needs an idempotency key and replays the same one', function () {
    app('auth')->forgetGuards();
    $this->putJson(policies_url(), ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'expected_version' => 0], $this->manager)->assertStatus(400);

    $key = (string) Str::uuid7();
    put_policy($this->manager, ['approval_mode' => 'MANUAL'], key: $key)->assertOk();
    put_policy($this->manager, ['approval_mode' => 'MANUAL'], key: $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.version', 1);
});

it('audits a change with the changed settings only', function () {
    put_policy($this->manager, ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => true])->assertOk();

    $log = DB::table('audit_logs')->where('action', 'booking_policy.changed')->sole();
    expect([$log->clinic_id, $log->subject_type, $log->subject_id])->toBe([$this->clinicId, 'scheduling_policy', DB::table('scheduling_policies')->where('scope_id', $this->locationId)->value('id')])
        ->and($log->actor_user_id)->not->toBeNull()
        ->and(json_decode((string) $log->changes, true))->toEqual(['scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'version' => 1,
            'reservation_fee_type' => [null, 'PERCENT'], 'reservation_fee_basis_points' => [null, 2000], 'reservation_fee_deductible' => [null, true]]);
});

it('refuses what the database would allow', function (array $body, string $field) {
    put_policy($this->manager, $body)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => [$field]]);

    expect(DB::table('scheduling_policies')->where('scope_type', '!=', 'PLATFORM')->count())->toBe(0);
})->with([
    'a non-deductible fixed fee (D-47)' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => false], 'reservation_fee_deductible'],
    'a non-deductible percentage (D-47)' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => false], 'reservation_fee_deductible'],
    'a doctor row' => [['scope_type' => 'DOCTOR', 'scope_id' => '01999999-9999-7999-8999-999999999999'], 'scope_type'],
    'the platform row' => [['scope_type' => 'PLATFORM'], 'scope_type'],
    'cancellation hours, which bookings read today' => [['free_cancellation_hours' => 12], 'free_cancellation_hours'],
    'a deadline without hours' => [['cancellation_rule' => 'DEADLINE'], 'cancellation_rule'],
    'an unknown setting' => [['noshow_refund_percent' => 100], 'noshow_refund_percent'],
    'no version' => [['expected_version' => null], 'expected_version'],
    'a fixed fee without an amount' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_deductible' => true], 'reservation_fee_amount'],
    'a fee of zero' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 0, 'reservation_fee_deductible' => true], 'reservation_fee_amount'],
    'a fee as a fraction' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 1.5, 'reservation_fee_deductible' => true], 'reservation_fee_amount'],
    'a fee above the limit' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 100000001, 'reservation_fee_deductible' => true], 'reservation_fee_amount'],
    'an amount with a percentage' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_amount' => 100, 'reservation_fee_deductible' => true], 'reservation_fee_amount'],
    'more than all of it' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 10001, 'reservation_fee_deductible' => true], 'reservation_fee_basis_points'],
    'a fee without deductibility' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000], 'reservation_fee_deductible'],
    'deductibility without a fee' => [['reservation_fee_type' => 'NONE', 'reservation_fee_deductible' => true], 'reservation_fee_deductible'],
    'an amount without a type' => [['reservation_fee_amount' => 100], 'reservation_fee_amount'],
    'a reduced follow-up without a share' => [['followup_rule' => 'REDUCED', 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC'], 'followup_basis_points'],
    'a waiver without which visits' => [['followup_rule' => 'WAIVED', 'followup_scope' => 'CLINIC'], 'followup_applies_to'],
    'a waiver without where' => [['followup_rule' => 'WAIVED', 'followup_applies_to' => 'ANY_SERVICE'], 'followup_scope'],
    'a period on the standard rule' => [['followup_rule' => 'STANDARD', 'followup_window_days' => 10], 'followup_window_days'],
    'a period too long' => [['followup_rule' => 'WAIVED', 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC', 'followup_window_days' => 3651], 'followup_window_days'],
    'no desk method in the list' => [['desk_methods' => []], 'desk_methods'],
    'an unknown desk method' => [['desk_methods' => ['GCASH']], 'desk_methods.0'],
    'a desk method twice' => [['desk_methods' => ['CASH', 'CASH']], 'desk_methods.0'],
]);

it('answers 404 to anyone outside the clinic, also a global role', function (string $who) {
    $headers = match ($who) {
        'another clinic' => clinic_with_manager('Diliman Medical Clinic')[2],
        'patient' => session_for(patient_account()),
        'admin' => session_for(account(Role::Admin)),
        'super admin' => session_for(account(Role::SuperAdmin)),
    };

    get_policies($headers)->assertNotFound();
    get_policies($headers, path: '/history')->assertNotFound();
    put_policy($headers, ['approval_mode' => 'MANUAL'])->assertNotFound();
    // Also before validation: nothing about the request is told to someone without standing.
    put_policy($headers, ['scope_type' => 'PLATFORM'])->assertNotFound();
    expect(DB::table('scheduling_policies')->count())->toBe(1);
})->with(['another clinic', 'patient', 'admin', 'super admin']);

it('gives its own clinic nothing of another clinic by its ids', function () {
    [$otherClinic, $otherLocation, $otherManager] = clinic_with_manager('Diliman Medical Clinic');
    [$mode, $online] = policy_modes();

    put_policy($otherManager, ['scope_id' => $this->locationId], $otherClinic)->assertNotFound();
    put_policy($otherManager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode], $otherClinic)->assertNotFound();
    put_policy($this->manager, ['scope_id' => $otherLocation])->assertNotFound();
    // An online service belongs to the doctor, not to a clinic.
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $online])->assertNotFound();
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $this->locationId])->assertNotFound();
    DB::table('doctor_service_modes')->where('id', $mode)->update(['status' => 'INACTIVE']);
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode])->assertNotFound();

    expect(DB::table('scheduling_policies')->count())->toBe(1);
});

it('refuses staff of the clinic, who lack the permission', function () {
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff);

    get_policies($staff)->assertForbidden();
    get_policies($staff, path: '/history')->assertForbidden();
    put_policy($staff, ['approval_mode' => 'MANUAL'])->assertForbidden();
    put_policy($staff, ['scope_type' => 'PLATFORM'])->assertForbidden();
    expect(DB::table('scheduling_policies')->count())->toBe(1);
});

it('needs a signed-in account', function () {
    app('auth')->forgetGuards();

    $this->getJson(policies_url())->assertUnauthorized();
    $this->getJson(policies_url(path: '/history'))->assertUnauthorized();
    $this->putJson(policies_url(), [])->assertUnauthorized();
});

it('keeps a manager of one location to that location', function () {
    $second = add_location($this->clinicId, $this->manager);
    [, $local] = clinic_member($this->clinicId, Role::ClinicManager, $second);
    put_policy($this->manager, ['approval_mode' => 'MANUAL'])->assertOk();

    put_policy($local, ['expected_version' => 1, 'approval_mode' => 'AUTO'])->assertForbidden();
    put_policy($local, ['scope_id' => $second, 'approval_mode' => 'AUTO'])->assertOk();

    expect(collect(get_policies($local)->assertOk()->json('data'))->pluck('scope_id')->all())->toBe([$second])
        ->and(collect(get_policies($local, path: '/history')->assertOk()->json('data'))->pluck('scope_id')->all())->toBe([$second])
        ->and(collect(get_policies($this->manager)->assertOk()->json('data'))->pluck('scope_id')->all())->toEqualCanonicalizing([$this->locationId, $second]);
});

it('pages the history: who changed which setting and when, newest first', function () {
    put_policy($this->manager, ['approval_mode' => 'MANUAL', 'desk_methods' => ['CASH']])->assertOk();
    $this->travel(1)->minutes();
    put_policy($this->manager, ['expected_version' => 1, 'approval_mode' => 'MANUAL', 'desk_methods' => ['CASH', 'CARD']])->assertOk();
    $managerId = DB::table('clinic_members')->where('clinic_id', $this->clinicId)->value('user_id');

    $first = get_policies($this->manager, path: '/history?per_page=1')->assertOk()->assertJsonPath('meta', ['page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2])->json('data');
    $second = get_policies($this->manager, path: '/history?per_page=1&page=2')->assertOk()->json('data');

    expect($first[0]['version'])->toBe(2)->and($first[0]['changed'])->toBe(['desk_methods'])->and($first[0]['changed_by'])->toBe($managerId)
        ->and($first[0]['settings']['desk_methods'])->toBe(['CASH', 'CARD'])->and($first[0]['effective_until'])->toBeNull()
        ->and($second[0]['version'])->toBe(1)->and($second[0]['changed'])->toBe(['approval_mode', 'desk_methods'])
        ->and($second[0]['effective_until'])->toBe($first[0]['effective_from']);
});

it('reads the settings and the history with as many queries for several rows as for one', function () {
    [$mode] = policy_modes();
    [$second] = policy_modes('7654321');
    put_policy($this->manager, ['approval_mode' => 'MANUAL'])->assertOk();
    $count = function (string $path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        get_policies($this->manager, path: $path)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    [$list, $history] = [$count(''), $count('/history')];

    add_location($this->clinicId, $this->manager);
    put_policy($this->manager, ['expected_version' => 1, 'approval_mode' => 'AUTO'])->assertOk();
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode, 'approval_mode' => 'AUTO'])->assertOk();
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $second, 'approval_mode' => 'AUTO'])->assertOk();

    expect($count(''))->toBe($list)->and($count('/history'))->toBe($history);
});

/** A location row made by hand, with the given dates. No endpoint makes one with an end or a later start. */
function dated_policy_row(string $from, ?string $until = null): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId,
        'effective_from' => $from, 'effective_until' => $until, 'reservation_hold_minutes' => 3, 'max_advance_booking_days' => 5]);
}

it('refuses to save over a row that ends, which would make it permanent (review book4 B-1)', function () {
    dated_policy_row('2026-01-01 00:00:00+00', now()->addDays(7)->toIso8601String());
    $later = fn () => app(SchedulingPolicies::class)->resolve((string) Str::uuid7(), $this->locationId, at: now()->addDays(8));
    $before = $later();

    put_policy($this->manager, ['expected_version' => 1, 'approval_mode' => 'MANUAL'])->assertStatus(422)->assertJsonValidationErrors('scope_id');

    expect(DB::table('scheduling_policies')->where('scope_id', $this->locationId)->count())->toBe(1)->and($later())->toBe($before);
});

it('refuses to save while a row is planned for later (review book4 B-2)', function () {
    dated_policy_row(now()->addDays(30)->toIso8601String());

    put_policy($this->manager, ['expected_version' => 1, 'approval_mode' => 'MANUAL'])->assertStatus(422)->assertJsonValidationErrors('scope_id');

    expect(DB::table('scheduling_policies')->where('scope_id', $this->locationId)->count())->toBe(1);
});

/** A location row made by hand with its own settings, to start at $from. */
function set_policy_row(string $from, array $values, ?string $until = null, ?string $createdAt = null): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId,
        'effective_from' => $from, 'effective_until' => $until, ...($createdAt === null ? [] : ['created_at' => $createdAt]), ...$values]);
}

it('answers with the settings in force now and names a change planned for later beside them', function () {
    set_policy_row('2026-01-01 00:00:00+00', ['approval_mode' => 'MANUAL', 'pay_at_clinic' => true]);
    $from = now()->addMinutes(10)->startOfSecond()->utc(); // near enough for the session to outlive it
    set_policy_row($from->toIso8601String(), ['approval_mode' => 'AUTO']);

    get_policies($this->manager)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.version', 2)
        ->assertJsonPath('data.0.effective_from', '2026-01-01T00:00:00+00:00')
        ->assertJsonPath('data.0.settings', array_replace(UNSET_SETTINGS, ['approval_mode' => 'MANUAL', 'pay_at_clinic' => true]))
        ->assertJsonPath('data.0.planned', ['from' => $from->toIso8601String(), 'settings' => array_replace(UNSET_SETTINGS, ['approval_mode' => 'AUTO'])]);

    // Its time comes: it is the one in force, and nothing is planned.
    $this->travelTo($from->addSecond());
    get_policies($this->manager)->assertOk()->assertJsonPath('data.0.settings.approval_mode', 'AUTO')->assertJsonMissingPath('data.0.planned');
});

it('shows nothing in force for a scope whose first change is still to come, and keeps its version', function () {
    $from = now()->addDays(30)->startOfSecond()->utc();
    set_policy_row($from->toIso8601String(), ['approval_mode' => 'MANUAL']);

    get_policies($this->manager)->assertOk()
        ->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.effective_from', null)->assertJsonPath('data.0.settings', UNSET_SETTINGS)
        ->assertJsonPath('data.0.planned.from', $from->toIso8601String())->assertJsonPath('data.0.planned.settings.approval_mode', 'MANUAL');
});

it('counts a save dated a few seconds ahead as in force, as a save itself does', function () {
    foreach (['MANUAL', 'AUTO', 'MANUAL'] as $version => $mode) {
        put_policy($this->manager, ['expected_version' => $version, 'approval_mode' => $mode])->assertOk();
    }

    get_policies($this->manager)->assertOk()->assertJsonPath('data.0.version', 3)->assertJsonPath('data.0.settings.approval_mode', 'MANUAL')->assertJsonMissingPath('data.0.planned');
});

it('shows the settings bookings still use until a planned change is due, also in its last minute (review book12 N-2)', function () {
    set_policy_row('2026-01-01 00:00:00+00', ['approval_mode' => 'MANUAL']);
    set_policy_row(now()->addSeconds(40)->toIso8601String(), ['approval_mode' => 'AUTO'], createdAt: now()->subDays(3)->toIso8601String());

    get_policies($this->manager)->assertOk()->assertJsonPath('data.0.settings.approval_mode', 'MANUAL')->assertJsonPath('data.0.planned.settings.approval_mode', 'AUTO');
});

it('reads a planned change with as many queries as none', function () {
    // The sign-in records "last used" once per new second: one query more or less by the clock alone (review book12 N-3).
    $this->freezeSecond();
    put_policy($this->manager, ['approval_mode' => 'MANUAL'])->assertOk();
    get_policies($this->manager)->assertOk();
    $without = query_count(fn () => get_policies($this->manager)->assertOk());
    set_policy_row(now()->addDays(30)->toIso8601String(), ['approval_mode' => 'AUTO']);

    expect(query_count(fn () => get_policies($this->manager)->assertOk()->assertJsonPath('data.0.planned.settings.approval_mode', 'AUTO')))->toBe($without);
});

it('still takes saves that follow each other within a second', function () {
    foreach (['MANUAL', 'AUTO', 'MANUAL', 'AUTO'] as $version => $mode) {
        put_policy($this->manager, ['expected_version' => $version, 'approval_mode' => $mode])->assertOk()->assertJsonPath('data.version', $version + 1);
    }
});

it('lists no settings of an ended service mode, and keeps them in the history (review book4 B-3)', function () {
    [$mode] = policy_modes();
    put_policy($this->manager, ['scope_type' => 'SERVICE_MODE', 'scope_id' => $mode, 'approval_mode' => 'MANUAL'])->assertOk();
    DB::table('doctor_service_modes')->where('id', $mode)->update(['status' => 'INACTIVE']);

    expect(array_column(get_policies($this->manager)->assertOk()->json('data'), 'scope_id'))->toBe([$this->locationId])
        ->and(array_column(get_policies($this->manager, path: '/history')->assertOk()->json('data'), 'scope_id'))->toBe([$mode]);
});
