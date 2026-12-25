<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Jobs\ExpireUnansweredBookings;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 7 (docs/decisions/booking-fees-design.md sections 4 to 6): a self-pay booking with no required reservation fee can
 * be paid at the clinic. It is confirmed, or waits for a clinic that approves by hand, takes no money, is limited per patient and account,
 * and can never show or create a refund. Behind the increment 5 switch.
 */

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
        app('auth')->forgetGuards();
        $id = $this->postJson('/api/v1/doctors/me/services', $service, $this->doctorHeaders)->assertCreated()->json('data.id');

        return $this->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    };
    $paid = $mode(in_person($this->locationId, 65000));
    $free = $mode(in_person($this->locationId, 0, 'Free follow-up'));
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($paid, '09:00', '13:00'), $shift($free, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $slots = fn (string $mode) => DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->where('doctor_service_mode_id', $mode)->orderBy('starts_at')->pluck('id')->all();
    $this->slots = $slots($paid);
    $this->freeSlots = $slots($free);
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
});

function desk_switch(bool $on = true): void
{
    app(Settings::class)->set('booking.clinic_settings_enabled', $on);
}

/** A clinic policy row written directly, on top of the platform's. */
function desk_policy(array $values): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId, 'effective_from' => '2027-01-01 00:00:00+00', ...$values]);
}

function desk_hold(array $headers, string $slotId, ?string $patientId = null): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId, ...($patientId === null ? [] : ['patient_profile_id' => $patientId])],
        [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

/** @return array<string, mixed> */
function desk_terms(array $headers, string $hold): array
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms", $headers)->assertOk()->json('data');
}

/** @param array<string, mixed> $body */
function desk_book(array $headers, string $hold, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', ...$body], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/** Books the slot to pay at the clinic, through the terms, as a client would. */
function desk_book_clinic(int $slot = 0, ?array $headers = null, ?string $patientId = null): TestResponse
{
    $headers ??= test()->headers;
    $hold = desk_hold($headers, test()->slots[$slot], $patientId);

    return desk_book($headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => desk_terms($headers, $hold)['terms_hash']]);
}

/** A refused booking leaves its hold; an account may keep only two, so it is released before the next try. */
function desk_refused(int $slot, ?array $headers = null, ?string $patientId = null): TestResponse
{
    $headers ??= test()->headers;
    $hold = desk_hold($headers, test()->slots[$slot], $patientId);
    $response = desk_book($headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => desk_terms($headers, $hold)['terms_hash']]);
    app('auth')->forgetGuards();
    test()->deleteJson("/api/v1/availability/holds/{$hold}", [], $headers)->assertSuccessful();

    return $response;
}

/** @param array<string, mixed> $body */
function desk_act(array $headers, string $id, string $action, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/{$action}", $body, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

function desk_show(array $headers, string $id): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/appointments/{$id}", $headers);
}

/** @return list<string> */
function desk_choices(array $terms): array
{
    return array_column($terms['payment_options'], 'choice');
}

/** Nothing was asked of any gateway, nothing was booked into the ledger, and there is no refund of any kind. */
function desk_expect_no_money(): void
{
    expect(DB::table('payments')->count())->toBe(0)->and(DB::table('payment_transactions')->count())->toBe(0)->and(DB::table('refunds')->count())->toBe(0);
}

it('books exactly as today while the switch is off, whatever is sent', function () {
    $hold = desk_hold($this->headers, $this->slots[0]);

    desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC'])->assertStatus(422)->assertJsonValidationErrors('accepted_terms');
    desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => str_repeat('a', 64)])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    expect(DB::table('appointments')->count())->toBe(0);

    desk_book($this->headers, $hold, ['payment_choice' => 'FULL_ONLINE'])->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');
    expect(DB::table('appointment_terms')->count())->toBe(0);
});

it('offers paying at the clinic when the clinic set nothing, and books it confirmed and unpaid', function () {
    desk_switch();
    $hold = desk_hold($this->headers, $this->slots[0]);
    $terms = desk_terms($this->headers, $hold);
    $money = fn (int $amount) => ['amount' => $amount, 'currency' => 'PHP'];
    expect($terms['payment_options'])->toBe([
        ['choice' => 'CLINIC', 'online_due' => $money(0), 'at_clinic_due' => $money(65000), 'approval_mode' => 'AUTO'],
        ['choice' => 'FULL_ONLINE', 'online_due' => $money(65000), 'at_clinic_due' => $money(0)],
    ]);

    $data = desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $terms['terms_hash']])
        ->assertCreated()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.fee.amount', 65000)->assertJsonPath('data.hold_expires_at', null)->json('data');

    expect((array) DB::table('appointment_terms')->sole())->toMatchArray(['payment_choice' => 'CLINIC', 'online_due' => 0, 'total_due' => 65000, 'approval_mode' => 'AUTO'])
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('CONVERTED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        ->and(desk_show($this->headers, $data['id'])->json('data.allowed_actions'))->not->toContain('pay');
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $data['id'], 'method' => 'GCASH'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(409);
    desk_expect_no_money();
});

it('still books online in full, when chosen and when nothing is chosen', function (array $body) {
    desk_switch();
    $hold = desk_hold($this->headers, $this->slots[0]);
    $hash = desk_terms($this->headers, $hold)['terms_hash'];

    desk_book($this->headers, $hold, [...$body, 'accepted_terms' => $hash])->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');

    expect((array) DB::table('appointment_terms')->sole())->toMatchArray(['payment_choice' => 'FULL_ONLINE', 'online_due' => 65000]);
})->with([[[]], [['payment_choice' => 'FULL_ONLINE']]]);

it('does not offer paying at the clinic, nor book it, when a reservation fee is required or the clinic takes online only', function (array $policy, array $online) {
    desk_switch();
    desk_policy($policy);
    $hold = desk_hold($this->headers, $this->slots[0]);
    $terms = desk_terms($this->headers, $hold);
    expect(desk_choices($terms))->toBe($online);

    desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $terms['terms_hash']])->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    expect(DB::table('appointments')->count())->toBe(0);
})->with([
    'a fixed fee' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true], ['RESERVATION_FEE', 'FULL_ONLINE']],
    'a percentage fee' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 1000, 'reservation_fee_deductible' => true], ['RESERVATION_FEE', 'FULL_ONLINE']],
    // Not charged yet (D-47 Q1), but the clinic asks for a fee: it must not be bypassed at the desk.
    'a fee on top of the consultation fee' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => false], ['FULL_ONLINE']],
    'online only' => [['pay_at_clinic' => false], ['FULL_ONLINE']],
]);

it('offers paying at the clinic when the clinic set no fee', function () {
    desk_switch();
    desk_policy(['reservation_fee_type' => 'NONE', 'pay_at_clinic' => true]);

    expect(desk_choices(desk_terms($this->headers, desk_hold($this->headers, $this->slots[0]))))->toBe(['CLINIC', 'FULL_ONLINE']);
});

it('refuses a payment choice that the visit does not have', function () {
    desk_switch();
    $free = desk_hold($this->headers, $this->freeSlots[0]);
    desk_book($this->headers, $free, ['payment_choice' => 'CLINIC', 'accepted_terms' => desk_terms($this->headers, $free)['terms_hash']])->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    // A free visit has no reservation fee to pay.
    desk_book($this->headers, $free, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => desk_terms($this->headers, $free)['terms_hash']])->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    desk_book($this->headers, $free, ['payer_type' => 'HMO', 'hmo_membership_id' => (string) Str::uuid7(), 'payment_choice' => 'CLINIC', 'accepted_terms' => str_repeat('a', 64)])
        ->assertStatus(422)->assertJsonValidationErrors('payment_choice');

    expect(DB::table('appointments')->count())->toBe(0);
});

it('refuses terms read before the clinic began to require a fee', function () {
    desk_switch();
    $hold = desk_hold($this->headers, $this->slots[0]);
    $hash = desk_terms($this->headers, $hold)['terms_hash'];
    desk_policy(['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]);

    desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    expect(DB::table('appointments')->count())->toBe(0);
});

it('waits for a clinic that approves by hand, and is confirmed, declined or expired with no money at all', function () {
    desk_switch();
    desk_policy(['approval_mode' => 'MANUAL']);
    $hold = desk_hold($this->headers, $this->slots[0]);
    $terms = desk_terms($this->headers, $hold);
    // The clinic approves every way to pay, online too (increment 9).
    expect($terms['approval_mode'])->toBe('MANUAL')->and(array_column($terms['payment_options'], 'approval_mode'))->toBe(['MANUAL', 'MANUAL']);

    $approved = desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $terms['terms_hash']])
        ->assertCreated()->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->assertJsonPath('data.confirm_by', CarbonImmutable::now()->addHours(24)->utc()->toIso8601ZuluString())->json('data.id');
    $declined = desk_book_clinic(1)->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->json('data.id');
    $unanswered = desk_book_clinic(2)->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->json('data.id');
    expect(DB::table('appointment_terms')->where('appointment_id', $approved)->value('approval_mode'))->toBe('MANUAL')
        ->and(desk_show($this->headers, $approved)->json('data.cancellation_preview'))->toMatchArray(['refund_eligibility' => null, 'refund_request_amount' => null]);

    desk_act($this->manager, $approved, 'approve')->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    desk_act($this->manager, $declined, 'decline')->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', null);
    $this->travel(25)->hours();
    app()->call([new ExpireUnansweredBookings, 'handle']);

    expect(DB::table('appointments')->where('id', $unanswered)->value('status'))->toBe('EXPIRED');
    desk_expect_no_money();
});

it('refuses a time too close for the clinic to approve, however it would be paid (HAG-169)', function () {
    desk_switch();
    desk_policy(['approval_mode' => 'MANUAL']);
    // 10:40: with an hour of notice and the clinic open from 08:00, it has its open hour until 08:40.
    $startsAt = CarbonImmutable::parse((string) DB::table('doctor_availability_slots')->where('id', $this->slots[4])->value('starts_at'));
    $this->travelTo($startsAt->subMinutes(125));
    $this->headers = session_for($this->patient);
    $hold = desk_hold($this->headers, $this->slots[4]);
    $hash = desk_terms($this->headers, $hold)['terms_hash'];
    $this->travel(6)->minutes();

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/availability/holds/{$hold}/terms", $this->headers)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    desk_book($this->headers, $hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    desk_book($this->headers, $hold, ['accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointments')->count())->toBe(0);
});

it('never shows or records a refund for an unpaid booking, before or after the free-cancel window', function (int $hoursBefore, string $who) {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->subHours($hoursBefore));
    $patient = session_for($this->patient);
    [, $staff] = clinic_member($this->clinicId, Role::ClinicManager);

    expect(desk_show($patient, $id)->assertOk()->json('data.cancellation_preview'))->toBe(['refund_eligibility' => null, 'refund_request_amount' => null, 'free_cancel_until' => null]);
    desk_act($who === 'patient' ? $patient : $staff, $id, 'cancel', ['reason' => $who === 'patient' ? 'OTHER' : 'CLINIC_CLOSED'])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', null);

    desk_expect_no_money();
})->with([[72, 'patient'], [2, 'patient'], [72, 'clinic']]);

it('records no refund entitlement for the no-show of an unpaid booking', function () {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->addHour());
    [, $staff] = clinic_member($this->clinicId, Role::ClinicManager);

    desk_act($staff, $id, 'no-show')->assertOk()->assertJsonPath('data.status', 'NO_SHOW')->assertJsonPath('data.refund_eligibility', null);

    expect(DB::table('appointments')->where('id', $id)->value('refund_eligibility'))->toBeNull();
    desk_expect_no_money();
});

it('lets the patient move an unpaid booking inside the free-cancel window, with no refund deadline on a proposed time', function () {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->subHours(2));
    $patient = session_for($this->patient);
    [, $staff] = clinic_member($this->clinicId, Role::ClinicManager);
    expect(desk_show($patient, $id)->json('data.allowed_actions'))->toContain('reschedule');

    desk_act($staff, $id, 'reschedule-proposals', ['slot_id' => $this->slots[7]])->assertCreated()->assertJsonPath('data.reschedule_proposal.free_cancel_until_if_accepted', null);
    desk_act($patient, $id, 'reschedule', ['reservation_id' => desk_hold($patient, $this->slots[8])])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    desk_expect_no_money();
});

it('limits the upcoming unpaid bookings of a patient to 3, leaving online payment and free visits open', function () {
    desk_switch();
    $first = desk_book_clinic(0)->assertCreated()->json('data.id');
    desk_book_clinic(1)->assertCreated();
    desk_book_clinic(2)->assertCreated();

    desk_refused(3)->assertStatus(422)->assertJsonPath('errors.payment_choice.0', 'This patient already has 3 upcoming appointments to pay at the clinic. Cancel one, or pay for this one online.');
    $hold = desk_hold($this->headers, $this->slots[4]);
    desk_book($this->headers, $hold, ['accepted_terms' => desk_terms($this->headers, $hold)['terms_hash']])->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');
    $free = desk_hold($this->headers, $this->freeSlots[0]);
    desk_book($this->headers, $free, ['accepted_terms' => desk_terms($this->headers, $free)['terms_hash']])->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');

    // One cancelled makes room again, and one whose time has passed no longer counts.
    desk_act($this->headers, $first, 'cancel', ['reason' => 'OTHER'])->assertOk();
    desk_book_clinic(5)->assertCreated();
    desk_refused(6)->assertStatus(422);
    DB::table('appointments')->where('doctor_availability_slot_id', $this->slots[1])->update(['starts_at' => '2027-03-01 01:00:00+00', 'ends_at' => '2027-03-01 01:20:00+00']);
    desk_book_clinic(6)->assertCreated();
});

it('limits the upcoming unpaid bookings of one account to 5 across its patients', function () {
    desk_switch();
    config(['appointments.unpaid_limits.upcoming_per_patient' => 3]);
    app('auth')->forgetGuards();
    $child = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    foreach ([0, 1, 2] as $slot) {
        desk_book_clinic($slot)->assertCreated();
    }
    desk_book_clinic(3, patientId: $child)->assertCreated();
    desk_book_clinic(4, patientId: $child)->assertCreated();

    desk_refused(5, patientId: $child)->assertStatus(422)->assertJsonPath('errors.payment_choice.0', 'Your account already has 5 upcoming appointments to pay at the clinic. Cancel one, or pay for this one online.');
    expect(DB::table('appointments')->count())->toBe(5);
});

it('is checked in and completed like any confirmed visit, and earns the doctor nothing online', function () {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->addMinutes(5));
    [, $staff] = clinic_member($this->clinicId, Role::ClinicManager);

    desk_act($staff, $id, 'check-in')->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');
    desk_act(session_for(User::findOrFail($this->doctor->user_id)), $id, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');

    expect(DB::table('financial_ledger')->count())->toBe(0);
    desk_expect_no_money();
});

/*
 * The reads of a booking say it is to be paid at the clinic and how much is due there, from its stored terms, so that no screen shows it
 * as paid or as waiting for a payment.
 */

it('says on every read of a pay-at-clinic booking what is due at the clinic', function () {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->assertJsonPath('data.due_at_clinic', ['amount' => 65000, 'currency' => 'PHP'])->json('data.id');
    // The price on the booking is what was accepted; a later price of the service changes nothing.
    DB::table('doctor_services')->where('fee_amount', 65000)->update(['fee_amount' => 70000]);
    $due = ['amount' => 65000, 'currency' => 'PHP'];

    foreach (['patient' => [$this->headers, ''], 'doctor' => [$this->doctorHeaders, '?as=doctor'], 'clinic' => [$this->manager, "?as=clinic&clinic_id={$this->clinicId}"]] as [$headers, $query]) {
        desk_show($headers, $id)->assertOk()->assertJsonPath('data.due_at_clinic', $due);
        app('auth')->forgetGuards();
        $this->getJson("/api/v1/appointments{$query}", $headers)->assertOk()->assertJsonPath('data.0.due_at_clinic', $due);
    }
});

it('says nothing is due once the visit will not take place', function (string $status) {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    DB::table('appointments')->where('id', $id)->update(['status' => $status]);

    desk_show($this->headers, $id)->assertOk()->assertJsonPath('data.due_at_clinic', ['amount' => 0, 'currency' => 'PHP']);
})->with(['CANCELLED', 'EXPIRED', 'NO_SHOW']);

it('says nothing about money at the clinic for a booking without terms or with nothing to pay, and none for one paid online', function () {
    // An unpaid online booking keeps its hold, and an account may keep two: the free visit, which keeps none, comes first.
    desk_switch();
    $hold = desk_hold($this->headers, $this->freeSlots[0]);
    $free = desk_book($this->headers, $hold, ['accepted_terms' => desk_terms($this->headers, $hold)['terms_hash']])->assertCreated()->json('data');
    $hold = desk_hold($this->headers, $this->slots[1]);
    $online = desk_book($this->headers, $hold, ['accepted_terms' => desk_terms($this->headers, $hold)['terms_hash']])->assertCreated()->json('data');
    desk_switch(false);
    $none = desk_book($this->headers, desk_hold($this->headers, $this->slots[0]))->assertCreated()->json('data');

    expect($online['due_at_clinic']['amount'])->toBe(0);
    foreach ([$none, $free] as $booking) {
        expect($booking)->not->toHaveKey('due_at_clinic')
            ->and(desk_show($this->headers, $booking['id'])->assertOk()->json('data'))->not->toHaveKey('due_at_clinic');
    }
});

it('reads a list of pay-at-clinic bookings with as many queries as one', function () {
    desk_switch();
    desk_book_clinic()->assertCreated();
    $queries = function (): int {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/appointments', $this->headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries(); // the first read of a session may also touch the device
    $one = $queries();
    desk_book_clinic(1)->assertCreated();
    desk_book_clinic(2)->assertCreated();

    expect($queries())->toBe($one);
});

/*
 * Review book7 B-1: the patient's own move of a booking with nothing paid online follows the clinic's rules for the new time. That way to
 * pay has to be offered still, and a clinic that approves by hand must give the new time itself.
 */

function desk_move(array $headers, string $id, int $slot): TestResponse
{
    $hold = desk_hold($headers, test()->slots[$slot]);
    $response = desk_act($headers, $id, 'reschedule', ['reservation_id' => $hold]);
    app('auth')->forgetGuards();
    if ($response->status() !== 200) {
        test()->deleteJson("/api/v1/availability/holds/{$hold}", [], $headers)->assertSuccessful();
    }

    return $response;
}

it('B-1: does not let a pay-at-clinic booking be moved to a time that needs a fee or the clinic\'s approval', function (array $policy) {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    $startsAt = DB::table('appointments')->value('starts_at');
    desk_policy($policy);

    desk_move($this->headers, $id, 3)->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');

    expect(DB::table('appointments')->value('starts_at'))->toBe($startsAt)->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
})->with([
    'a fee' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]],
    'approval by hand' => [['approval_mode' => 'MANUAL']],
    'online only' => [['pay_at_clinic' => false]],
]);

it('B-1: does not let a free visit be moved at a clinic that now approves by hand', function () {
    desk_switch();
    $hold = desk_hold($this->headers, $this->freeSlots[0]);
    $id = desk_book($this->headers, $hold)->assertCreated()->json('data.id');
    desk_policy(['approval_mode' => 'MANUAL']);
    $hold = desk_hold($this->headers, $this->freeSlots[2]);

    desk_act($this->headers, $id, 'reschedule', ['reservation_id' => $hold])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');
});

it('B-1: moves it when the clinic\'s settings did not change, and when the switch is off', function (bool $switch) {
    desk_switch();
    $id = desk_book_clinic()->assertCreated()->json('data.id');
    if (! $switch) {
        desk_policy(['approval_mode' => 'MANUAL']);
        desk_switch(false);
    }

    desk_move($this->headers, $id, 3)->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
})->with([true, false]);
