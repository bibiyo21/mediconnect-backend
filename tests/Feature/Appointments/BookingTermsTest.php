<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SchedulingPolicies;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 5 (docs/decisions/booking-fees-design.md sections 7 and 8): the terms of a booking, `accepted_terms`, the record
 * of what was accepted and the platform switch, which is off by default. With it off every booking is as before.
 */

const SWITCH_KEY = 'booking.clinic_settings_enabled';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $this->manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $this->doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $this->manager, $this->doctorHeaders);
    $mode = function (array $service): string {
        $id = $this->postJson('/api/v1/doctors/me/services', $service, $this->doctorHeaders)->assertCreated()->json('data.id');

        return $this->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    };
    $this->paidMode = $mode(in_person($this->locationId, 65000));
    $this->freeMode = $mode(in_person($this->locationId, 0, 'Free follow-up'));
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($this->paidMode, '09:00', '12:00'), $shift($this->freeMode, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $slots = fn (string $mode) => DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->where('doctor_service_mode_id', $mode)->orderBy('starts_at')->pluck('id')->all();
    $this->slots = $slots($this->paidMode);
    $this->freeSlots = $slots($this->freeMode);
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
});

function switch_on(mixed $value = true): void
{
    app(Settings::class)->set(SWITCH_KEY, $value);
}

function terms_hold(array $headers, string $slotId): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

function terms_of(array $headers, string $reservationId, string $query = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$reservationId}/terms{$query}", $headers);
}

function terms_book(array $headers, string $reservationId, ?string $accepted = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $reservationId, 'payer_type' => 'SELF_PAY', ...($accepted === null ? [] : ['accepted_terms' => $accepted])],
        [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/** A clinic policy row written directly, as an earlier switched-on period leaves it. */
function terms_policy_row(string $locationId, array $values, string $from = '2027-01-01'): string
{
    DB::table('scheduling_policies')->insert(['id' => $id = (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $locationId, 'effective_from' => $from.' 00:00:00+00', ...$values]);

    return $id;
}

/** The manager saves through the API; the new version is in force from this second. */
function save_policy(array $body, int $version = 0, ?string $clinicId = null, ?string $locationId = null, ?array $headers = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->putJson('/api/v1/clinics/'.($clinicId ?? test()->clinicId).'/booking-policies',
        ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => $locationId ?? test()->locationId, 'expected_version' => $version, ...$body],
        [...($headers ?? test()->manager), 'Idempotency-Key' => (string) Str::uuid7()]);
}

const DEADLINE_72 = ['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 72, 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true];

function snapshot_hours(): int
{
    return json_decode((string) DB::table('appointments')->value('policy_snapshot'), true)['free_cancellation_hours'];
}

it('is off by default: no terms, no new field, and saved clinic settings reach no booking', function () {
    terms_policy_row($this->locationId, ['cancellation_rule' => 'DEADLINE', 'booking_cancellation_hours' => 72]);
    save_policy(['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 48], 1)->assertStatus(422)->assertJsonValidationErrors('free_cancellation_hours');
    $hold = terms_hold($this->headers, $this->slots[0]);

    terms_of($this->headers, $hold)->assertNotFound();
    // Terms shown while the switch was on are no longer in force.
    terms_book($this->headers, $hold, str_repeat('a', 64))->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'terms_changed');
    expect(DB::table('appointments')->count())->toBe(0);

    terms_book($this->headers, $hold)->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT')->assertJsonPath('data.fee.amount', 65000);
    expect(snapshot_hours())->toBe(24)->and(DB::table('appointment_terms')->count())->toBe(0);
});

it('counts only the boolean true as switched on', function (mixed $value) {
    switch_on($value);

    terms_of($this->headers, terms_hold($this->headers, $this->slots[0]))->assertNotFound();
})->with([false, 'true', 1, 'on']);

it('shows what a booking of the held time costs and until when it can be cancelled free', function () {
    switch_on();
    save_policy(DEADLINE_72)->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', 72);
    $this->travel(1)->seconds();
    $hold = terms_hold($this->headers, $this->slots[0]);
    $startsAt = CarbonImmutable::parse((string) DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('starts_at'));

    $data = terms_of($this->headers, $hold)->assertOk()->json('data');

    expect($data)->toMatchArray([
        'reservation_id' => $hold, 'payer_type' => 'SELF_PAY',
        'consultation_fee' => ['amount' => 65000, 'currency' => 'PHP'],
        'reservation_fee' => ['amount' => 20000, 'currency' => 'PHP'],
        'reservation_fee_deductible' => true,
        'total_due' => ['amount' => 65000, 'currency' => 'PHP'],
        // Only what a booking can do today; a required fee leaves no paying all at the clinic.
        'payment_options' => [
            ['choice' => 'RESERVATION_FEE', 'online_due' => ['amount' => 20000, 'currency' => 'PHP'], 'at_clinic_due' => ['amount' => 45000, 'currency' => 'PHP']],
            ['choice' => 'FULL_ONLINE', 'online_due' => ['amount' => 65000, 'currency' => 'PHP'], 'at_clinic_due' => ['amount' => 0, 'currency' => 'PHP']],
        ],
        'approval_mode' => 'AUTO',
        'cancellation' => ['rule' => 'DEADLINE', 'free_cancellation_hours' => 72, 'free_cancel_until' => $startsAt->subHours(72)->utc()->toIso8601ZuluString(), 'kept_after_deadline' => ['amount' => 20000, 'currency' => 'PHP']],
        'no_show' => ['late_grace_minutes' => 15, 'refund_percent' => 0, 'kept' => ['amount' => 20000, 'currency' => 'PHP']],
    ])->and($data['terms_hash'])->toMatch('/^[0-9a-f]{64}$/')->and($data['hold_expires_at'])->not->toBeNull()
        ->and(terms_of($this->headers, $hold)->json('data.terms_hash'))->toBe($data['terms_hash'])
        ->and(DB::table('appointments')->count())->toBe(0)->and(DB::table('appointment_terms')->count())->toBe(0);
});

it('books on the accepted terms, applies the clinic\'s hours and keeps the record', function () {
    switch_on();
    save_policy(DEADLINE_72)->assertOk();
    $this->travel(1)->seconds();
    $hold = terms_hold($this->headers, $this->slots[0]);
    $hash = terms_of($this->headers, $hold)->json('data.terms_hash');

    $data = terms_book($this->headers, $hold, $hash)->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT')->assertJsonPath('data.fee.amount', 65000)->json('data');

    $row = (array) DB::table('appointment_terms')->sole();
    expect(snapshot_hours())->toBe(72)
        ->and($row)->toMatchArray([
            'appointment_id' => $data['id'], 'consultation_fee' => 65000, 'reservation_fee' => 20000, 'deductible' => true, 'total_due' => 65000, 'online_due' => 65000,
            'currency' => 'PHP', 'payment_choice' => 'FULL_ONLINE', 'approval_mode' => 'AUTO', 'cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 72,
        ])
        ->and(json_decode($row['policy_ids'], true))->toContain(DB::table('scheduling_policies')->where('scope_id', $this->locationId)->value('id'), DB::table('scheduling_policies')->where('scope_type', 'PLATFORM')->value('id'))
        ->and($row['accepted_at'])->not->toBeNull();
    $audit = DB::table('audit_logs')->where('action', 'appointments.terms_accepted')->sole();
    expect($audit->subject_id)->toBe($data['id'])->and($audit->clinic_id)->toBe($this->clinicId)
        ->and(json_decode((string) $audit->changes, true))->toMatchArray(['total_due' => 65000, 'online_due' => 65000, 'free_cancellation_hours' => 72]);

    // Switching off later changes nothing on the booking that was made.
    switch_on(false);
    expect(snapshot_hours())->toBe(72)->and((array) DB::table('appointment_terms')->sole())->toBe($row);
});

it('refuses terms that changed, books nothing, and books once they are read again', function (Closure $change) {
    switch_on();
    save_policy(DEADLINE_72)->assertOk();
    $this->travel(1)->seconds();
    $hold = terms_hold($this->headers, $this->slots[0]);
    $hash = terms_of($this->headers, $hold)->json('data.terms_hash');

    $change();
    $this->travel(1)->seconds();

    terms_book($this->headers, $hold, $hash)->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    expect(DB::table('appointments')->count())->toBe(0)->and(DB::table('appointment_terms')->count())->toBe(0)
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('ACTIVE');
    terms_book($this->headers, $hold, terms_of($this->headers, $hold)->json('data.terms_hash'))->assertCreated();
})->with([
    'the clinic changes the hours' => [fn () => save_policy([...DEADLINE_72, 'free_cancellation_hours' => 96], 1)->assertOk()],
    'the clinic changes the reservation fee' => [fn () => save_policy([...DEADLINE_72, 'reservation_fee_amount' => 30000], 1)->assertOk()],
    'the doctor changes the price' => [fn () => DB::table('doctor_services')->where('fee_amount', 65000)->update(['fee_amount' => 70000])],
]);

// Where the clinic has a rule of its own such a client is refused (update_required, BookingApprovalTest).
it('leaves a client that sends no accepted_terms as it was where the clinic set no rule, switch on', function () {
    switch_on();

    terms_book($this->headers, terms_hold($this->headers, $this->slots[0]))->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT')->assertJsonPath('data.fee.amount', 65000);

    expect(snapshot_hours())->toBe(24)->and(DB::table('appointment_terms')->count())->toBe(0);
});

it('asks nothing for a free visit and nothing online for an HMO visit, and an HMO hash does not book self-pay', function () {
    switch_on();
    save_policy(DEADLINE_72)->assertOk();
    $this->travel(1)->seconds();
    $free = terms_hold($this->headers, $this->freeSlots[0]);

    $data = terms_of($this->headers, $free)->assertOk()->json('data');
    expect($data['reservation_fee']['amount'])->toBe(0)->and($data['total_due']['amount'])->toBe(0)->and($data['payment_options'])->toBe([]);
    terms_book($this->headers, $free, $data['terms_hash'])->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');
    expect(DB::table('appointment_terms')->first(['online_due', 'payment_choice']))->toEqual((object) ['online_due' => 0, 'payment_choice' => null]);

    $paid = terms_hold($this->headers, $this->slots[0]);
    $hmo = terms_of($this->headers, $paid, '?payer_type=HMO')->assertOk()->json('data');
    expect($hmo['payer_type'])->toBe('HMO')->and($hmo['reservation_fee']['amount'])->toBe(0)->and($hmo['payment_options'])->toBe([]);
    terms_book($this->headers, $paid, $hmo['terms_hash'])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
});

it('gives no reservation fee that would be charged on top, which is not available yet', function () {
    switch_on();
    terms_policy_row($this->locationId, ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => false]);

    $data = terms_of($this->headers, terms_hold($this->headers, $this->slots[0]))->assertOk()->json('data');

    expect($data['reservation_fee']['amount'])->toBe(0)->and($data['total_due']['amount'])->toBe(65000)->and($data['reservation_fee_deductible'])->toBeTrue();
});

it('gives the terms only to who may book the hold', function () {
    switch_on();
    $hold = terms_hold($this->headers, $this->slots[0]);

    terms_of([], $hold)->assertUnauthorized();
    terms_of(session_for(patient_account()), $hold)->assertNotFound();
    terms_of(bearer(enroll_mfa(account(Role::FinanceOfficer))[2]), $hold)->assertForbidden();
    terms_of($this->headers, (string) Str::uuid7())->assertNotFound();
    terms_of($this->headers, $hold, '?payer_type=CASH')->assertStatus(422);

    $this->travel(11)->minutes();
    terms_of($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
});

it('never gives one clinic\'s settings to another clinic\'s booking', function () {
    switch_on();
    [$otherClinic, $otherLocation, $otherManager] = clinic_with_manager('Reyes Clinic');
    save_policy(DEADLINE_72, clinicId: $otherClinic, locationId: $otherLocation, headers: $otherManager)->assertOk();
    $this->travel(1)->seconds();

    $data = terms_of($this->headers, terms_hold($this->headers, $this->slots[0]))->assertOk()->json('data');

    expect($data['reservation_fee']['amount'])->toBe(0)->and($data['cancellation']['free_cancellation_hours'])->toBe(24);
});

it('refuses terms for a time whose location and service mode do not belong together', function () {
    switch_on();
    $hold = terms_hold($this->headers, $this->slots[0]);
    [, $otherLocation] = clinic_with_manager('Reyes Clinic');
    DB::table('doctor_availability_slots')->where('id', $this->slots[0])->update(['clinic_location_id' => $otherLocation]);

    terms_of($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    terms_book($this->headers, $hold, str_repeat('a', 64))->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
});

it('lets a clinic set the hours only with a deadline and the switch on, apart from the hours resolve() reads', function () {
    switch_on();
    $doctor = (string) Str::uuid7();
    $resolve = fn () => app(SchedulingPolicies::class)->resolve($doctor, $this->locationId, at: now()->addMinute());
    $before = $resolve();
    $column = fn () => DB::table('scheduling_policies')->where('scope_id', $this->locationId)->whereNull('effective_until')->value('booking_cancellation_hours');

    save_policy(['cancellation_rule' => 'DEADLINE'])->assertStatus(422)->assertJsonValidationErrors('cancellation_rule');
    save_policy(['cancellation_rule' => 'FREE', 'free_cancellation_hours' => 48])->assertStatus(422)->assertJsonValidationErrors('free_cancellation_hours');
    save_policy(['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 721])->assertStatus(422)->assertJsonValidationErrors('free_cancellation_hours');
    save_policy(['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 48])->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', 48);
    expect($column())->toBe(48)->and($resolve())->toBe($before);

    // Left out: the hours of the version before stay.
    save_policy(['cancellation_rule' => 'DEADLINE', 'approval_mode' => 'AUTO'], 1)->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', 48);
    switch_on(false);
    save_policy(['cancellation_rule' => 'DEADLINE', 'approval_mode' => 'MANUAL'], 2)->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', 48);
    expect($column())->toBe(48)->and($resolve())->toBe($before);
    save_policy(['cancellation_rule' => 'FREE'], 3)->assertOk()->assertJsonPath('data.settings.free_cancellation_hours', null);
    expect($column())->toBeNull();
});

it('keeps the record unchangeable and refuses impossible ones, by direct SQL', function () {
    switch_on();
    $hold = terms_hold($this->headers, $this->freeSlots[0]);
    terms_book($this->headers, $hold, terms_of($this->headers, $hold)->json('data.terms_hash'))->assertCreated();
    $row = (array) DB::table('appointment_terms')->sole();
    $refused = function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'accepted';
    };

    expect($refused(fn () => DB::table('appointment_terms')->update(['online_due' => 0])))->not->toBe('accepted')
        ->and($refused(fn () => DB::table('appointment_terms')->delete()))->not->toBe('accepted')
        ->and((array) DB::table('appointment_terms')->sole())->toBe($row);

    // Another booking's row, one impossible value at a time.
    $other = terms_hold($this->headers, $this->slots[0]);
    terms_book($this->headers, $other)->assertCreated();
    $good = [...$row, 'appointment_id' => DB::table('appointments')->where('fee_amount', 65000)->value('id'), 'consultation_fee' => 65000, 'total_due' => 65000, 'online_due' => 65000];
    foreach ([
        ['online_due' => 65001], ['online_due' => -1], ['total_due' => 70000], ['deductible' => false, 'reservation_fee' => 100], ['reservation_fee' => 65001],
        ['consultation_fee' => -1], ['payment_choice' => 'LATER'], ['approval_mode' => 'MAYBE'], ['cancellation_rule' => 'NEVER'], ['free_cancellation_hours' => null], ['free_cancellation_hours' => -1],
    ] as $bad) {
        expect($refused(fn () => DB::table('appointment_terms')->insert([...$good, ...$bad])))->toBe('23514', json_encode($bad));
    }
    expect($refused(fn () => DB::table('appointment_terms')->insert($good)))->toBe('accepted')
        ->and($refused(fn () => DB::table('appointment_terms')->insert($good)))->toBe('23505');

    $policy = fn (array $values) => $refused(fn () => terms_policy_row((string) Str::uuid7(), $values));
    expect($policy(['booking_cancellation_hours' => 12]))->toBe('23514')
        ->and($policy(['cancellation_rule' => 'FREE', 'booking_cancellation_hours' => 12]))->toBe('23514')
        ->and($policy(['cancellation_rule' => 'DEADLINE', 'booking_cancellation_hours' => 721]))->toBe('23514')
        ->and($policy(['cancellation_rule' => 'DEADLINE']))->toBe('23514')
        ->and($policy(['cancellation_rule' => 'DEADLINE', 'booking_cancellation_hours' => 0]))->toBe('accepted');
});

it('judges the accepted terms at one time for the whole booking', function () {
    switch_on();
    save_policy(DEADLINE_72)->assertOk();
    $this->travel(1)->seconds();
    $hold = terms_hold($this->headers, $this->slots[0]);
    $hash = terms_of($this->headers, $hold)->json('data.terms_hash');
    // Two saves in one second: the second version is in force a second later (review book4, "the one-second delay").
    save_policy([...DEADLINE_72, 'free_cancellation_hours' => 80], 1)->assertOk();
    save_policy([...DEADLINE_72, 'free_cancellation_hours' => 96], 2)->assertOk();
    $hash = terms_of($this->headers, $hold)->json('data.terms_hash');
    // The clock moves on while the booking runs, past the moment the second version starts.
    $moved = false;
    DB::listen(function ($query) use (&$moved) {
        if (! $moved && str_contains($query->sql, 'from "doctor_availability_slots"') && str_contains($query->sql, 'for update')) {
            $moved = true;
            test()->travel(2)->seconds();
        }
    });

    terms_book($this->headers, $hold, $hash)->assertCreated();

    expect($moved)->toBeTrue()->and(snapshot_hours())->toBe(80)->and(DB::table('appointment_terms')->value('free_cancellation_hours'))->toBe(80);
});
