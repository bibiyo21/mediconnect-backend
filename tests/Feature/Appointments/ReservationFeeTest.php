<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 8 (docs/decisions/booking-fees-design.md sections 4 to 6): a deductible reservation fee paid online. The server
 * takes it from the terms the patient accepted, confirms only when exactly that is captured, and every read says what is paid and what is
 * due at the clinic. Behind the increment 5 switch. The database backstop and the races need commits and are in tests/Concurrency.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    fake_messages();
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
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
});

/** The clinic asks for a fee of 200.00 that is part of the consultation fee of 650.00, unless told otherwise. */
function rf_policy(array $values = []): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId,
        'effective_from' => '2027-01-01 00:00:00+00', 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true, ...$values]);
}

function rf_hold(string $slotId, ?array $headers = null): string
{
    app('auth')->forgetGuards();
    $headers ??= test()->headers;

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

/** @return array<string, mixed> */
function rf_terms(string $hold): array
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms", test()->headers)->assertOk()->json('data');
}

/** @param array<string, mixed> $body */
function rf_post(string $hold, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', ...$body], [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/**
 * Books the slot paying the reservation fee only, through the terms, as a client would.
 *
 * @return array{appointment: string, hold: string}
 */
function rf_book(int $slot = 0, string $choice = 'RESERVATION_FEE'): array
{
    $hold = rf_hold(test()->slots[$slot]);
    $id = rf_post($hold, ['payment_choice' => $choice, 'accepted_terms' => rf_terms($hold)['terms_hash']])->assertCreated()->json('data.id');

    return ['appointment' => $id, 'hold' => $hold];
}

function rf_pay(string $appointmentId, array $extra = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $appointmentId, 'method' => 'GCASH', ...$extra],
        [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

function rf_provider(string $paymentId): string
{
    return (string) DB::table('payments')->where('id', $paymentId)->value('provider_payment_id');
}

/** The payer approves at the gateway (for this amount, by default the one asked) and the gateway calls us. */
function rf_paid(string $paymentId, ?int $amount = null, string $event = 'evt_1'): void
{
    fake_gateway()->settle(rf_provider($paymentId), PaymentStatus::Paid, $amount);
    post_webhook(...fake_gateway()->webhook(rf_provider($paymentId), 'payment.paid', $event))->assertOk();
}

/** @return array{appointment: string, hold: string, payment: string} a booking whose reservation fee is captured */
function rf_confirmed(int $slot = 0): array
{
    $case = rf_book($slot);
    $payment = rf_pay($case['appointment'])->assertCreated()->json('data.id');
    rf_paid($payment, event: "evt_{$slot}");

    return [...$case, 'payment' => $payment];
}

function rf_show(string $id, ?array $headers = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/appointments/{$id}", $headers ?? test()->headers)->assertOk();
}

/** @param array<string, mixed> $body */
function rf_act(array $headers, string $id, string $action, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/{$action}", $body, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/** @return array{paid_online: int, due_online: int, due_at_clinic: int} */
function rf_money(string $id, ?array $headers = null): array
{
    $data = rf_show($id, $headers)->json('data');

    return ['paid_online' => $data['paid_online']['amount'], 'due_online' => $data['due_online']['amount'], 'due_at_clinic' => $data['due_at_clinic']['amount']];
}

/** @return list<string> "TYPE account direction amount" of every posting */
function rf_ledger(): array
{
    return DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')->orderBy('l.id')->get(['t.transaction_type', 'l.account_type', 'l.direction', 'l.amount'])
        ->map(fn ($r) => "{$r->transaction_type} {$r->account_type} {$r->direction} {$r->amount}")->all();
}

/** A platform rule in force on the test clock, in place of the seeded one. */
function rf_rate(?int $basisPoints, ?int $fixed = null): void
{
    DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->whereNull('effective_until')->update(['effective_until' => '2027-03-02 00:00:00+00']);
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'rate_basis_points' => $basisPoints, 'fixed_amount' => $fixed,
        'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2027-03-02 00:00:00+00']);
}

function rf_money_of(int $amount): array
{
    return ['amount' => $amount, 'currency' => 'PHP'];
}

it('offers paying the reservation fee only, with the rest at the clinic, or everything online', function (array $rule, int $fee) {
    rf_policy($rule);

    expect(rf_terms(rf_hold($this->slots[0]))['payment_options'])->toBe([
        ['choice' => 'RESERVATION_FEE', 'online_due' => rf_money_of($fee), 'at_clinic_due' => rf_money_of(65000 - $fee)],
        ['choice' => 'FULL_ONLINE', 'online_due' => rf_money_of(65000), 'at_clinic_due' => rf_money_of(0)],
    ]);
})->with([
    'fixed' => [[], 20000],
    // 33.33% of 650.00 is 216.645: rounded down.
    'a percentage' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => 3333], 21664],
]);

it('does not offer it where it cannot be charged or leaves nothing to pay at the clinic', function (array $rule, array $choices) {
    rf_policy($rule);
    $hold = rf_hold($this->slots[0]);
    $terms = rf_terms($hold);

    expect(array_column($terms['payment_options'], 'choice'))->toBe($choices);
    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => $terms['terms_hash']])->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    expect(DB::table('appointments')->count())->toBe(0);
})->with([
    'a fee on top of the consultation fee (Q1)' => [['reservation_fee_deductible' => false], ['FULL_ONLINE']],
    'the clinic takes money online only' => [['pay_at_clinic' => false], ['FULL_ONLINE']],
    'a fee as large as the consultation fee' => [['reservation_fee_amount' => 90000], ['FULL_ONLINE']],
    'no fee' => [['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null], ['CLINIC', 'FULL_ONLINE']],
]);

it('needs the accepted terms, and refuses the choice on a free or an HMO visit', function () {
    rf_policy();
    $hold = rf_hold($this->slots[0]);
    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE'])->assertStatus(422)->assertJsonValidationErrors('accepted_terms');
    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'payer_type' => 'HMO', 'hmo_membership_id' => (string) Str::uuid7(), 'accepted_terms' => str_repeat('a', 64)])
        ->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    $free = rf_hold($this->freeSlots[0]);
    rf_post($free, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => rf_terms($free)['terms_hash']])->assertStatus(422)->assertJsonValidationErrors('payment_choice');
    expect(DB::table('appointments')->count())->toBe(0);
});

it('takes none of it while the switch is off', function () {
    rf_policy();
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    $hold = rf_hold($this->slots[0]);

    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => str_repeat('a', 64)])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    $data = rf_post($hold)->assertCreated()->json('data');
    rf_pay($data['id'])->assertCreated()->assertJsonPath('data.amount.amount', 65000)->assertJsonMissingPath('data.due_at_clinic');
    expect(DB::table('appointment_terms')->count())->toBe(0)
        ->and(rf_show($data['id'])->json('data'))->not->toHaveKey('paid_online')->not->toHaveKey('due_online')->not->toHaveKey('due_at_clinic');
});

it('charges the reservation fee the server stored, confirms on its capture and says what is paid and due', function () {
    rf_policy();
    rf_rate(1000);
    $case = rf_book();

    expect(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and((array) DB::table('appointment_terms')->first(['payment_choice', 'consultation_fee', 'reservation_fee', 'total_due', 'online_due']))
        ->toBe(['payment_choice' => 'RESERVATION_FEE', 'consultation_fee' => 65000, 'reservation_fee' => 20000, 'total_due' => 65000, 'online_due' => 20000])
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 0, 'due_online' => 20000, 'due_at_clinic' => 45000]);

    // The client's money fields are ignored; a change of the clinic's rule after booking changes nothing.
    rf_policy(['reservation_fee_amount' => 30000, 'effective_from' => '2027-02-01 00:00:00+00']);
    $payment = rf_pay($case['appointment'], ['amount' => 1, 'currency' => 'USD', 'status' => 'PAID'])->assertCreated()
        ->assertJsonPath('data.amount', rf_money_of(20000))->assertJsonPath('data.due_at_clinic', rf_money_of(45000))->json('data.id');
    rf_paid($payment);

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 45000])
        ->and(rf_ledger())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 20000', 'PAYMENT_CAPTURE DOCTOR_PAYABLE C 20000', 'COMMISSION DOCTOR_PAYABLE D 2000', 'COMMISSION PLATFORM_COMMISSION C 2000']);
    rf_show($case['appointment'])->assertJsonPath('data.fee.amount', 65000);
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/payments/{$payment}", $this->headers)->assertOk()->assertJsonPath('data.due_at_clinic', rf_money_of(45000));
});

it('charges a fixed commission once, on the part paid online, never more than it', function (int $fixed, int $taken) {
    rf_policy();
    rf_rate(null, $fixed);
    rf_confirmed();

    expect((int) DB::table('payment_commission_snapshots')->value('commission_amount'))->toBe($taken)
        ->and((int) DB::table('payment_commission_snapshots')->value('captured_amount'))->toBe(20000);
})->with([[5000, 5000], [25000, 20000]]);

it('shows the clinic and the doctor the same amounts, and nobody else anything', function () {
    rf_policy();
    $case = rf_confirmed();
    $expected = ['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 45000];

    expect(rf_money($case['appointment'], $this->manager))->toBe($expected)
        ->and(rf_money($case['appointment'], $this->doctorHeaders))->toBe($expected);
    app('auth')->forgetGuards();
    $row = $this->getJson("/api/v1/appointments?as=clinic&clinic_id={$this->clinicId}", $this->manager)->assertOk()->json('data.0');
    expect($row['paid_online'])->toBe(rf_money_of(20000))->and($row['due_at_clinic'])->toBe(rf_money_of(45000));
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/appointments/{$case['appointment']}", session_for(patient_account()))->assertNotFound();
});

it('shows the amounts of a booking paid in full online too', function () {
    rf_policy();
    $case = rf_book(0, 'FULL_ONLINE');
    expect(rf_money($case['appointment']))->toBe(['paid_online' => 0, 'due_online' => 65000, 'due_at_clinic' => 0]);
    $payment = rf_pay($case['appointment'])->assertCreated()->assertJsonPath('data.amount.amount', 65000)->assertJsonPath('data.due_at_clinic', rf_money_of(0))->json('data.id');

    rf_paid($payment);

    expect(rf_money($case['appointment']))->toBe(['paid_online' => 65000, 'due_online' => 0, 'due_at_clinic' => 0]);
});

it('sends no amounts for a booking made without accepted terms', function () {
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    $appointment = rf_post(rf_hold($this->slots[0]))->assertCreated()->json('data.id');
    rf_pay($appointment)->assertCreated()->assertJsonMissingPath('data.due_at_clinic');

    expect(rf_show($appointment)->json('data'))->not->toHaveKey('paid_online')->not->toHaveKey('due_online')->not->toHaveKey('due_at_clinic');
});

it('pays a reduced follow-up fee as the reservation fee', function () {
    rf_policy(['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC']);
    // An earlier completed visit of this patient at this clinic.
    $first = rf_book(1, 'FULL_ONLINE');
    DB::table('appointments')->where('id', $first['appointment'])->update(['status' => 'COMPLETED', 'starts_at' => '2027-03-01 01:00:00+00', 'ends_at' => '2027-03-01 01:20:00+00']);

    $case = rf_book();
    rf_pay($case['appointment'])->assertCreated()->assertJsonPath('data.amount.amount', 10000)->assertJsonPath('data.due_at_clinic.amount', 55000);
});

it('confirms only the exact amount: any other goes to Finance and books nothing to the doctor', function (int $taken) {
    rf_policy();
    $case = rf_book();
    $payment = rf_pay($case['appointment'])->assertCreated()->json('data.id');

    rf_paid($payment, $taken);

    expect(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 0, 'due_online' => 20000, 'due_at_clinic' => 45000])
        ->and(DB::table('refunds')->get(['reason_note', 'status', 'amount'])->all())->toEqual([(object) ['reason_note' => 'AMOUNT_MISMATCH', 'status' => 'REQUESTED', 'amount' => $taken]])
        ->and(rf_ledger())->toBe(["ADJUSTMENT GATEWAY_CLEARING D {$taken}", "ADJUSTMENT ADJUSTMENT C {$taken}"]);
})->with(['the whole fee' => 65000, 'too little' => 100]);

it('treats a late payment as today: the same time if it is still free, else all of it back', function (bool $taken) {
    rf_policy();
    $case = rf_book();
    $payment = rf_pay($case['appointment'])->assertCreated()->json('data.id');
    $this->travel(31)->minutes();
    app(SlotHolds::class)->expireDue();
    $this->headers = session_for($this->patient);
    if ($taken) {
        $this->headers = session_for(patient_account());
        rf_hold($this->slots[0]);
        $this->headers = session_for($this->patient);
    }

    rf_paid($payment);
    post_webhook(...fake_gateway()->webhook(rf_provider($payment), 'payment.paid', 'evt_again'))->assertOk();
    app(PaymentSettlement::class)->sync($payment, ConfirmedVia::Reconciliation);

    $appointment = DB::table('appointments')->where('id', $case['appointment'])->value('status');
    if (! $taken) {
        expect($appointment)->toBe('CONFIRMED')->and(DB::table('refunds')->count())->toBe(0)
            ->and(rf_money($case['appointment']))->toBe(['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 45000]);

        return;
    }
    expect($appointment)->toBe('EXPIRED')
        ->and(DB::table('refunds')->get(['reason_code', 'status', 'amount'])->all())->toEqual([(object) ['reason_code' => 'LATE_PAYMENT_SLOT_LOST', 'status' => 'SUCCEEDED', 'amount' => 20000]])
        ->and(fake_gateway()->refundsOf(rf_provider($payment)))->toBe([20000])
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 0, 'due_online' => 0, 'due_at_clinic' => 0])
        ->and(rf_ledger())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 20000', 'PAYMENT_CAPTURE REFUND_PAYABLE C 20000', 'REFUND REFUND_PAYABLE D 20000', 'REFUND GATEWAY_CLEARING C 20000']);
})->with(['time still free' => false, 'time taken' => true]);

it('returns it all when the payer cancelled the payment and the money still arrives', function () {
    rf_policy();
    $case = rf_book();
    $payment = rf_pay($case['appointment'])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/payments/{$payment}/cancel", [], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    rf_paid($payment);

    expect(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('refunds')->get(['reason_code', 'status', 'amount'])->all())->toEqual([(object) ['reason_code' => 'PAYMENT_CANCELLED_BY_PAYER', 'status' => 'SUCCEEDED', 'amount' => 20000]])
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 0, 'due_online' => 20000, 'due_at_clinic' => 45000]);
});

/*
 * Cancelling before increment 10 (refund amounts from terms): the rules the booking already has (D-22) apply to the captured reservation
 * fee, and a cancel by the clinic or doctor always returns all of it.
 */

it('asks to refund the whole reservation fee on a free cancel', function () {
    rf_policy();
    $case = rf_confirmed();
    $preview = rf_show($case['appointment'])->json('data.cancellation_preview');
    expect($preview['refund_eligibility'])->toBe('FULL')->and($preview['refund_request_amount'])->toBe(rf_money_of(20000));

    rf_act($this->headers, $case['appointment'], 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL')
        ->assertJsonPath('data.due_at_clinic.amount', 0);

    expect((array) DB::table('refunds')->first(['reason_code', 'status', 'amount']))->toBe(['reason_code' => 'PATIENT_CANCELLATION', 'status' => 'REQUESTED', 'amount' => 20000])
        // Still with the platform until Finance decides and the provider returns it.
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 0]);
});

it('keeps the reservation fee after the deadline the patient accepted, and asks nothing more', function () {
    rf_policy();
    $case = rf_confirmed();
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila'));
    $this->headers = session_for($this->patient);

    rf_act($this->headers, $case['appointment'], 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');

    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(1)
        ->and(rf_money($case['appointment']))->toBe(['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 0]);
});

it('returns all of the reservation fee when the clinic cancels, whatever the platform percentage says', function () {
    rf_policy();
    $case = rf_confirmed();
    DB::statement("UPDATE appointments SET policy_snapshot = jsonb_set(policy_snapshot::jsonb, '{doctor_cancel_refund_percent}', '50') WHERE id = ?", [$case['appointment']]);

    rf_act($this->manager, $case['appointment'], 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    expect((array) DB::table('refunds')->first(['reason_code', 'amount']))->toBe(['reason_code' => 'DOCTOR_CANCELLATION', 'amount' => 20000])
        ->and(DB::table('appointments')->value('refund_eligibility'))->toBe('FULL');
});

it('records a no-show as today: nothing returned, nothing more owed at the desk', function () {
    rf_policy();
    $case = rf_confirmed();
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00', 'Asia/Manila'));

    rf_act(session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]), $case['appointment'], 'no-show')->assertOk();

    expect(DB::table('appointments')->value('refund_eligibility'))->toBe('NONE')->and(DB::table('refunds')->count())->toBe(0);
    $this->headers = session_for($this->patient);
    expect(rf_money($case['appointment']))->toBe(['paid_online' => 20000, 'due_online' => 0, 'due_at_clinic' => 0]);
});

it('uses the same number of queries for one reservation-fee booking and for several', function () {
    rf_policy();
    rf_confirmed();
    $list = function () {
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/appointments', $this->headers)->assertOk();
    };
    $list();
    $one = query_count($list);
    rf_confirmed(1);
    rf_confirmed(2);

    expect(query_count($list))->toBe($one);
});

/*
 * Booking fees increment 12: the clinic manager waives the reservation fee of a booking that waits for it. The booking is then confirmed
 * with nothing paid online and all of it due at the clinic.
 */

function rf_waive(array $headers, string $id, array $body = ['reason_code' => 'GOODWILL'], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/fee-waiver", $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function rf_waivers(): array
{
    return DB::table('reservation_fee_waivers')->get(['appointment_id', 'source', 'amount_waived', 'reason_code'])->map(fn (object $row) => (array) $row)->all();
}

/** Makes the account a patient too, with a profile of their own. */
function rf_as_patient(User $user): PatientProfile
{
    app(RoleAssignment::class)->assignApproved($user, Role::Patient);

    return PatientProfile::query()->where('user_id', $user->id)->first()
        ?? PatientProfile::factory()->create(['user_id' => $user->id, 'first_name' => 'Ben', 'last_name' => 'Reyes', 'date_of_birth' => '1990-05-01']);
}

it('waives the fee for the clinic manager: confirmed, nothing paid online, the whole fee due at the clinic, and recorded', function () {
    rf_policy();
    $case = rf_book();
    $id = $case['appointment'];
    expect(rf_show($id, $this->manager)->json('data.allowed_actions'))->toContain('waive_fee');

    $answer = rf_waive($this->manager, $id)->assertOk()->assertJsonPath('data.status', 'CONFIRMED')
        ->assertJsonPath('data.due_at_clinic', ['amount' => 65000, 'currency' => 'PHP'])->json('data');

    expect($answer)->not->toHaveKey('paid_online')->not->toHaveKey('due_online')->and($answer['hold_expires_at'])->toBeNull()
        ->and(rf_waivers())->toBe([['appointment_id' => $id, 'source' => 'STAFF', 'amount_waived' => 20000, 'reason_code' => 'GOODWILL']])
        ->and(DB::table('reservation_fee_waivers')->value('authorized_by'))->toBe(DB::table('clinic_members')->where('member_role', 'CLINIC_MANAGER')->value('user_id'))
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'CONFIRMED')->get(['actor_type', 'reason'])->map(fn (object $r) => (array) $r)->all())
        ->toBe([['actor_type' => 'STAFF', 'reason' => 'FEE_WAIVED']])
        ->and(DB::table('appointment_slot_reservations')->where('id', $case['hold'])->value('status'))->toBe('CONVERTED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED');
    $audit = DB::table('audit_logs')->where('action', 'appointments.fee_waived')->sole();
    expect((string) json_encode($audit))->toContain('GOODWILL', '20000')->and($audit->clinic_id)->toBe($this->clinicId);
    // The patient is told, with no amount in the notice.
    expect(DB::table('notifications')->where('type', 'appointments.confirmed')->count())->toBeGreaterThan(0);

    $mine = rf_show($id)->json('data');
    expect($mine['allowed_actions'])->not->toContain('pay')->not->toContain('waive_fee')->and($mine['due_at_clinic']['amount'])->toBe(65000)
        ->and($mine['cancellation_preview']['refund_eligibility'])->toBeNull()
        ->and(rf_show($id, $this->manager)->json('data.allowed_actions'))->not->toContain('waive_fee');
    rf_pay($id)->assertStatus(409)->assertJsonPath('reason_code', 'not_awaiting_payment');
    expect(DB::table('payments')->count())->toBe(0)->and(rf_ledger())->toBe([]);
});

it('says on every read that the clinic waived the fee, without who or why', function () {
    rf_policy();
    $waived = rf_book(0)['appointment'];
    $paid = rf_confirmed(1)['appointment'];
    expect(rf_show($waived)->json('data.reservation_fee_waived_by_clinic'))->toBeFalse();
    rf_waive($this->manager, $waived)->assertOk()->assertJsonPath('data.reservation_fee_waived_by_clinic', true);

    foreach ([[$this->headers, 'patient'], [$this->manager, 'clinic'], [$this->doctorHeaders, 'doctor']] as [$headers, $as]) {
        expect(rf_show($waived, $headers)->json('data.reservation_fee_waived_by_clinic'))->toBeTrue()
            ->and(rf_show($paid, $headers)->json('data.reservation_fee_waived_by_clinic'))->toBeFalse();
        app('auth')->forgetGuards();
        $query = $as === 'clinic' ? "?as=clinic&clinic_id={$this->clinicId}" : "?as={$as}";
        $listed = array_column($this->getJson("/api/v1/appointments{$query}", $headers)->assertOk()->json('data'), 'reservation_fee_waived_by_clinic', 'id');
        expect($listed[$waived])->toBeTrue()->and($listed[$paid])->toBeFalse();
    }
    // Neither the reason nor the manager is told to anybody.
    expect((string) rf_show($waived)->getContent())->not->toContain('GOODWILL')->not->toContain((string) DB::table('reservation_fee_waivers')->value('authorized_by'));
});

it('records it once: the same key answers again, a new one is refused', function () {
    rf_policy();
    $id = rf_book()['appointment'];
    $key = (string) Str::uuid7();

    $first = rf_waive($this->manager, $id, key: $key)->assertOk()->json('data');
    rf_waive($this->manager, $id, key: $key)->assertOk()->assertJsonPath('data', $first);
    rf_waive($this->manager, $id)->assertStatus(409)->assertJsonPath('reason_code', 'already_waived');

    expect(rf_waivers())->toHaveCount(1)->and(DB::table('audit_logs')->where('action', 'appointments.fee_waived')->count())->toBe(1);
});

it('lets nobody else waive it', function (string $who, int $status) {
    rf_policy();
    $id = rf_book()['appointment'];
    $headers = match ($who) {
        'clinic staff' => clinic_member($this->clinicId, Role::ClinicStaff)[1],
        'the doctor' => $this->doctorHeaders,
        'the patient' => $this->headers,
        'a super admin' => bearer(enroll_mfa(account(Role::SuperAdmin))[2]),
        'an admin' => bearer(enroll_mfa(account(Role::Admin))[2]),
        'finance' => bearer(enroll_mfa(account(Role::FinanceOfficer))[2]),
        'a manager of another clinic' => clinic_with_manager('Reyes Clinic')[2],
        'a manager of another location' => clinic_member($this->clinicId, Role::ClinicManager, add_location($this->clinicId, tap($this->manager, fn () => app('auth')->forgetGuards())))[1],
    };

    rf_waive($headers, $id)->assertStatus($status);

    expect(rf_waivers())->toBe([])->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT');
})->with([
    ['clinic staff', 403], ['the doctor', 403], ['the patient', 403], ['a super admin', 403], ['an admin', 403], ['finance', 403],
    ['a manager of another clinic', 404], ['a manager of another location', 404],
]);

it('lets a manager waive neither their own fee nor that of someone they act for', function (string $whose) {
    rf_policy();
    [$member, $headers] = clinic_member($this->clinicId, Role::ClinicManager);
    $profile = rf_as_patient($member);
    $body = [];
    if ($whose === 'their dependant') {
        app('auth')->forgetGuards();
        $body['patient_profile_id'] = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Reyes', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
            'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    }
    app('auth')->forgetGuards();
    $hold = $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->slots[0], ...$body], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
    app('auth')->forgetGuards();
    $hash = $this->getJson("/api/v1/availability/holds/{$hold}/terms", $headers)->assertOk()->json('data.terms_hash');
    app('auth')->forgetGuards();
    $id = $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', 'payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => $hash],
        [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');

    rf_waive($headers, $id)->assertForbidden();
    expect(rf_show($id, $headers)->json('data.allowed_actions'))->not->toContain('waive_fee')->and(rf_waivers())->toBe([]);
    // A colleague may.
    rf_waive($this->manager, $id)->assertOk();
    expect($profile->id)->not->toBeEmpty();
})->with(['their own', 'their dependant']);

it('takes one of the listed reasons only', function (array $body) {
    rf_policy();
    $id = rf_book()['appointment'];

    rf_waive($this->manager, $id, $body)->assertStatus(422)->assertJsonValidationErrors('reason_code');
    expect(rf_waivers())->toBe([]);
})->with([[[]], [['reason_code' => 'FOLLOW_UP']], [['reason_code' => 'HYPERTENSION']]]);

it('takes every listed reason', function (string $reason) {
    rf_policy();
    $id = rf_book()['appointment'];

    rf_waive($this->manager, $id, ['reason_code' => $reason])->assertOk();
    expect(rf_waivers()[0]['reason_code'])->toBe($reason);
})->with(['FOLLOW_UP_VISIT', 'ONLINE_PAYMENT_NOT_POSSIBLE', 'CLINIC_ERROR', 'GOODWILL', 'OTHER']);

it('refuses a booking that is not waiting for its reservation fee', function (string $case, string $reason) {
    rf_policy();
    $booked = rf_book(choice: $case === 'paid in full online' ? 'FULL_ONLINE' : 'RESERVATION_FEE');
    $id = $booked['appointment'];
    match ($case) {
        'after the payment' => rf_paid(rf_pay($id)->assertCreated()->json('data.id')),
        'hold ended, not swept' => $this->travel(11)->minutes(),
        'hold swept' => [$this->travel(11)->minutes(), app(SlotHolds::class)->expireDue()],
        'cancelled' => rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk(),
        'already reduced by the follow-up rule' => DB::table('reservation_fee_waivers')->insert(['appointment_id' => $id, 'source' => 'POLICY', 'reason_code' => 'FOLLOW_UP', 'amount_waived' => 10000]),
        'paid in full online' => null,
    };
    $before = DB::table('appointments')->value('status');
    $manager = $this->manager;

    rf_waive($manager, $id)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', $reason);

    expect(DB::table('appointments')->value('status'))->toBe($before)->and(DB::table('reservation_fee_waivers')->where('source', 'STAFF')->count())->toBe(0)
        ->and(rf_show($id, $manager)->json('data.allowed_actions'))->not->toContain('waive_fee');
})->with([
    ['after the payment', 'not_awaiting_payment'], ['hold ended, not swept', 'hold_expired'], ['hold swept', 'not_awaiting_payment'],
    ['cancelled', 'not_awaiting_payment'], ['already reduced by the follow-up rule', 'already_waived'], ['paid in full online', 'nothing_to_waive'],
]);

it('refuses a booking made without accepted terms', function () {
    // Made before the clinic set a rule: afterwards a client that shows no terms cannot book there (update_required).
    $id = rf_post(rf_hold($this->slots[0]))->assertCreated()->json('data.id');
    rf_policy();

    rf_waive($this->manager, $id)->assertStatus(409)->assertJsonPath('reason_code', 'nothing_to_waive');
});

it('closes the open payment, and returns in full money that arrives after all', function () {
    rf_policy();
    $id = rf_book()['appointment'];
    $payment = rf_pay($id)->assertCreated()->json('data.id');

    rf_waive($this->manager, $id)->assertOk();
    expect(DB::table('payments')->value('status'))->toBe('CANCELLED');
    rf_paid($payment);

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('refunds')->get(['amount', 'status', 'reason_code'])->map(fn (object $r) => (array) $r)->all())
        ->toBe([['amount' => 20000, 'status' => 'REQUESTED', 'reason_code' => 'SERVICE_ISSUE']])
        // Owed back to the payer: nothing for the doctor, no commission.
        ->and(rf_ledger())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 20000', 'PAYMENT_CAPTURE REFUND_PAYABLE C 20000'])
        ->and(rf_show($id)->json('data.due_at_clinic.amount'))->toBe(65000);
});

it('asks nothing back and nothing more when a waived booking is cancelled or missed', function (string $event) {
    rf_policy();
    $id = rf_book()['appointment'];
    rf_waive($this->manager, $id)->assertOk();
    match ($event) {
        'patient' => rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', null),
        'clinic' => rf_act($this->manager, $id, 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk()->assertJsonPath('data.refund_eligibility', null),
        'no-show' => [$this->travelTo(CarbonImmutable::parse('2027-03-08 09:30', 'Asia/Manila')), rf_act(clinic_member($this->clinicId, Role::ClinicStaff)[1], $id, 'no-show')->assertOk()],
    };

    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('appointments')->value('refund_eligibility'))->toBeNull();
})->with(['patient', 'clinic', 'no-show']);

it('lets the patient move a waived booking wherever a paid one could go', function (array $change) {
    rf_policy();
    $id = rf_book()['appointment'];
    rf_waive($this->manager, $id)->assertOk();
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update($change);

    rf_act($this->headers, $id, 'reschedule', ['reservation_id' => rf_hold($this->slots[3])])->assertOk()->assertJsonPath('data.due_at_clinic.amount', 65000);
})->with([
    'nothing changed' => [['reservation_fee_amount' => 20000]],
    'the clinic now takes online payment only' => [['pay_at_clinic' => false]],
]);

it('after the free cancellation time, moves a waived booking only where the clinic takes money at the clinic', function (bool $still) {
    rf_policy();
    $id = rf_book()['appointment'];
    rf_waive($this->manager, $id)->assertOk();
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['pay_at_clinic' => $still]);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila')); // an hour before the visit

    $moved = rf_act(session_for($this->patient), $id, 'reschedule', ['reservation_id' => rf_hold($this->slots[8], session_for($this->patient))]);

    $still ? $moved->assertOk() : $moved->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');
})->with([true, false]);

it('moves a flagged waived booking under the same rules as a flagged paid one (review book12 B-3)', function (array $change, bool $moves) {
    rf_policy();
    $waived = rf_book(0)['appointment'];
    rf_waive($this->manager, $waived)->assertOk();
    $paid = rf_confirmed(1)['appointment'];
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update($change);
    DB::table('appointments')->update(['needs_rescheduling' => true]);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila')); // an hour before the visit

    foreach ([[$waived, 7], [$paid, 8]] as [$id, $slot]) {
        $patient = session_for($this->patient);
        $moved = rf_act($patient, $id, 'reschedule', ['reservation_id' => rf_hold($this->slots[$slot], $patient)]);
        $moves ? $moved->assertOk() : $moved->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');
    }
})->with([
    'nothing changed' => [['reservation_fee_amount' => 20000], true],
    'the clinic now takes online payment only' => [['pay_at_clinic' => false], true],
    'the clinic now approves by hand' => [['approval_mode' => 'MANUAL'], false],
]);

it('counts a waived booking against no limit, as a paid one is not counted', function () {
    config(['appointments.unpaid_limits.upcoming_per_patient' => 1]);
    rf_policy();
    rf_waive($this->manager, rf_book()['appointment'])->assertOk();
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null]);
    $hold = rf_hold($this->slots[1]);

    rf_post($hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => rf_terms($hold)['terms_hash']])->assertCreated();
});

it('takes no waiver while the switch is off', function () {
    rf_policy();
    $id = rf_book()['appointment'];
    app(Settings::class)->set('booking.clinic_settings_enabled', false);

    rf_waive($this->manager, $id)->assertNotFound();

    expect(rf_waivers())->toBe([])->and(rf_show($id, $this->manager)->json('data.allowed_actions'))->not->toContain('waive_fee');
});

it('uses the same number of queries for one waived and one waiting booking and for several', function () {
    rf_policy();
    rf_waive($this->manager, rf_book(0)['appointment'])->assertOk();
    $count = function (): int {
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/appointments', $this->headers)->assertOk();

        return query_count(function () {
            app('auth')->forgetGuards();
            $this->getJson('/api/v1/appointments', $this->headers)->assertOk();
        });
    };
    rf_book(1);
    $one = $count();
    rf_waive($this->manager, rf_book(2)['appointment'])->assertOk();
    rf_book(3);

    expect($count())->toBe($one);
});

it('asks for the desk amount of a payment with one query (review book8 A-5)', function () {
    rf_policy();
    $full = rf_book(0, 'FULL_ONLINE')['appointment'];
    $feeOnly = rf_book(1)['appointment'];
    $due = fn (string $id) => app(PayableAppointments::class)->paymentFacts($id)['due_at_clinic'];

    expect(query_count(fn () => $due($full)))->toBe(1)->and(query_count(fn () => $due($feeOnly)))->toBe(1)
        ->and($due($full))->toBe(0)->and($due($feeOnly))->toBe(45000);
});

it('does not ask whether a patient may act for themselves at the desk on their own read (review book8 A-5)', function () {
    rf_policy();
    $id = rf_confirmed()['appointment'];
    $profiles = 0;
    rf_show($id); // warms the caches
    DB::listen(function ($query) use (&$profiles) {
        $profiles += (int) str_contains($query->sql, 'from "patient_profiles" where "patient_profiles"."id" =');
    });
    rf_show($id);

    expect($profiles)->toBeLessThanOrEqual(PROFILE_LOOKUPS_OF_A_PATIENT_READ);
});

it('does not ask it where no desk action is possible, for staff or the doctor (review book12 N-1)', function (string $who) {
    rf_policy();
    $id = rf_confirmed()['appointment'];
    rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk();
    $headers = $who === 'the doctor' ? $this->doctorHeaders : clinic_member($this->clinicId, Role::ClinicStaff)[1];
    rf_show($id, $headers); // warms the caches
    $profiles = 0;
    DB::listen(function ($query) use (&$profiles) {
        $profiles += (int) str_contains($query->sql, 'from "patient_profiles" where "patient_profiles"."id" =');
    });
    rf_show($id, $headers);

    expect($profiles)->toBeLessThanOrEqual(PROFILE_LOOKUPS_OF_A_CLOSED_VISIT);
})->with(['clinic staff', 'the doctor']);

// The standing checks of viewing, cancelling and moving; none for desk actions that the status rules out.
const PROFILE_LOOKUPS_OF_A_CLOSED_VISIT = 5;

const PROFILE_LOOKUPS_OF_A_PATIENT_READ = 6;

/* Booking fees increment 13: what the patient paid at the clinic for a self-pay visit, in part-payments, never above what is due there. */

/** A visit booked under the fee rule and completed. @return array{0: string, 1: array<string, string>} the appointment and a clinic staff member */
function sd_completed(string $choice = 'RESERVATION_FEE', int $slot = 0, array $policy = []): array
{
    if (! DB::table('scheduling_policies')->where('scope_id', test()->locationId)->exists()) {
        rf_policy($policy);
    }
    if ($choice === 'RESERVATION_FEE') {
        $id = rf_confirmed($slot)['appointment'];
    } else {
        $id = rf_book($slot, $choice)['appointment'];
        if ($choice === 'FULL_ONLINE') {
            rf_paid(rf_pay($id)->assertCreated()->json('data.id'), event: "evt_full_{$slot}");
        }
    }
    test()->travelTo(CarbonImmutable::parse('2027-03-08 13:00', 'Asia/Manila')->addMinutes(2 * $slot)); // apart, so the sign-ins are not throttled
    test()->headers = session_for(test()->patient);
    $staff = clinic_member(test()->clinicId, Role::ClinicStaff)[1];
    rf_act($staff, $id, 'check-in')->assertOk();
    rf_act($staff, $id, 'complete')->assertOk();

    return [$id, $staff];
}

/** @param array<string, mixed> $body */
function sd_record(array $headers, string $id, array $body, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/clinic-payment", $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function sd_void(string $recordId): TestResponse
{
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/admin/clinic-payments/{$recordId}/void", ['reason' => 'WRONG_AMOUNT'], [...$finance, 'Idempotency-Key' => (string) Str::uuid7()]);
}

it('takes part-payments up to what is due, charges no commission on them, and shows the balance to everyone on the visit', function () {
    rf_rate(1000);
    [$id, $staff] = sd_completed();
    $ledger = rf_ledger();
    expect(rf_show($id, $staff)->json('data.allowed_actions'))->toContain('record_clinic_payment');

    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH', 'reference' => 'SLIP-7/2027'])->assertCreated()
        ->assertJsonPath('data.kind', 'SELF_PAY')->assertJsonPath('data.method', 'CASH')->assertJsonPath('data.reference', 'SLIP-7/2027')
        ->assertJsonPath('data.amount_due', 45000)->assertJsonPath('data.amount_collected', 10000)->assertJsonPath('data.shortfall_reason', null);

    // Sessions from before the clock moved to the visit day have expired.
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $doctor = session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user);

    foreach (['patient' => $this->headers, 'staff' => $staff, 'manager' => $manager, 'doctor' => $doctor] as $who => $headers) {
        $data = rf_show($id, $headers)->json('data');
        expect($data['due_at_clinic'])->toBe(rf_money_of(35000), $who)->and($data['paid_at_clinic'])->toBe(rf_money_of(10000))
            ->and($data['clinic_payment']['amount_collected'])->toBe(10000)->and(array_column($data['desk_payments'], 'method'))->toBe(['CASH'])
            ->and(array_key_exists('reference', $data['desk_payments'][0]))->toBe(in_array($who, ['staff', 'manager'], true), $who);
    }
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/appointments', $this->headers)->assertOk()->assertJsonPath('data.0.due_at_clinic.amount', 35000)->assertJsonPath('data.0.paid_at_clinic.amount', 10000);
    $payment = DB::table('payments')->value('id');
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/payments/{$payment}", $this->headers)->assertOk()->assertJsonPath('data.due_at_clinic.amount', 35000);

    sd_record($staff, $id, ['amount_collected' => 35000, 'method' => 'CARD'])->assertCreated()->assertJsonPath('data.amount_due', 45000);

    expect(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(0))
        ->and(rf_show($id, $staff)->json('data.allowed_actions'))->not->toContain('record_clinic_payment')
        ->and(rf_ledger())->toBe($ledger)
        ->and(DB::table('clinic_payments')->sum('commission_amount'))->toEqual(0)
        ->and(DB::table('audit_logs')->where('action', 'clinic_payments.recorded')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'clinic_payments.recorded')->pluck('changes')->implode(''))->not->toContain('SLIP-7');
    sd_record($staff, $id, ['amount_collected' => 1, 'method' => 'CASH'])->assertStatus(409)->assertJsonPath('reason_code', 'already_recorded');
});

it('refuses a desk payment that is more than is still due, or says too little about itself', function (array $body, string $field) {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 40000, 'method' => 'CASH'])->assertCreated();

    sd_record($staff, $id, $body)->assertStatus(422)->assertJsonValidationErrorFor($field);

    expect(DB::table('clinic_payments')->count())->toBe(1);
})->with([
    'more than is due' => [['amount_collected' => 5001, 'method' => 'CASH'], 'amount_collected'],
    'nothing' => [['amount_collected' => 0, 'method' => 'CASH'], 'amount_collected'],
    'no method' => [['amount_collected' => 5000], 'method'],
    'an unknown method' => [['amount_collected' => 5000, 'method' => 'GCASH'], 'method'],
    'a shortfall reason' => [['amount_collected' => 4000, 'method' => 'CASH', 'shortfall_reason' => 'LEGAL_DISCOUNT'], 'shortfall_reason'],
    'a note as the reference' => [['amount_collected' => 5000, 'method' => 'CASH', 'reference' => 'Juan: check-up, hypertension'], 'reference'],
    'a name and a diagnosis as the reference' => [['amount_collected' => 5000, 'method' => 'CASH', 'reference' => 'Juan Dela Cruz HIV positive'], 'reference'],
    'a name with a number as the reference' => [['amount_collected' => 5000, 'method' => 'CASH', 'reference' => 'J. Cruz 12'], 'reference'],
    'a reference with no number' => [['amount_collected' => 5000, 'method' => 'CASH', 'reference' => 'Juan-Cruz'], 'reference'],
]);

it('records a desk payment once for one key', function () {
    [$id, $staff] = sd_completed();
    $key = (string) Str::uuid7();
    $first = sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'], $key)->assertCreated()->json('data.id');

    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'], $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first);
    sd_record($staff, $id, ['amount_collected' => 20000, 'method' => 'CASH'], $key)->assertStatus(422);

    expect(DB::table('clinic_payments')->count())->toBe(1);
});

it('lets only a member of the visit\'s location record it, and nobody who booked it', function () {
    [$id, $staff] = sd_completed();
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $elsewhere = add_location($this->clinicId, tap($manager, fn () => app('auth')->forgetGuards()));
    $body = ['amount_collected' => 10000, 'method' => 'CASH'];

    sd_record($this->headers, $id, $body)->assertForbidden();
    sd_record(session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user), $id, $body)->assertForbidden();
    sd_record(clinic_member($this->clinicId, Role::ClinicStaff, $elsewhere)[1], $id, $body)->assertNotFound();
    sd_record(session_for(patient_account()), $id, $body)->assertNotFound();
    [$booker, $bookerHeaders] = clinic_member($this->clinicId, Role::ClinicManager);
    DB::table('appointments')->where('id', $id)->update(['booked_by_user_id' => $booker->id]);
    sd_record($bookerHeaders, $id, $body)->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
    expect(rf_show($id, $bookerHeaders)->json('data.allowed_actions'))->not->toContain('record_clinic_payment')->and(DB::table('clinic_payments')->count())->toBe(0);

    sd_record($staff, $id, $body)->assertCreated();
});

it('records nothing before the visit is completed, or where nothing is due at the clinic', function () {
    rf_policy();
    $open = rf_confirmed()['appointment'];
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    sd_record($staff, $open, ['amount_collected' => 100, 'method' => 'CASH'])->assertStatus(409)->assertJsonPath('reason_code', 'visit_not_completed');

    [$online, $staff] = sd_completed('FULL_ONLINE', 1);
    sd_record($staff, $online, ['amount_collected' => 100, 'method' => 'CASH'])->assertStatus(409)->assertJsonPath('reason_code', 'nothing_to_pay');
    expect(rf_show($online, $staff)->json('data.allowed_actions'))->not->toContain('record_clinic_payment')->and(DB::table('clinic_payments')->count())->toBe(0);
});

it('takes all of the fee at the desk for a visit to be paid at the clinic, also by a staff waiver', function (bool $waived) {
    if ($waived) {
        rf_policy();
        $id = rf_book()['appointment'];
        rf_waive($this->manager, $id)->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-03-08 13:00', 'Asia/Manila'));
        $this->headers = session_for($this->patient);
        $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
        rf_act($staff, $id, 'check-in')->assertOk();
        rf_act($staff, $id, 'complete')->assertOk();
    } else {
        [$id, $staff] = sd_completed('CLINIC', policy: ['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null, 'pay_at_clinic' => true]);
    }

    sd_record($staff, $id, ['amount_collected' => 65001, 'method' => 'CASH'])->assertStatus(422);
    sd_record($staff, $id, ['amount_collected' => 65000, 'method' => 'OTHER'])->assertCreated()->assertJsonPath('data.amount_due', 65000);

    expect(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(0));
})->with(['pay at clinic' => [false], 'waived by staff' => [true]]);

it('records no self-pay desk money while the switch is off, and shows what was recorded before', function () {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();
    app(Settings::class)->set('booking.clinic_settings_enabled', false);

    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertStatus(409)->assertJsonPath('reason_code', 'not_self_pay_at_clinic');
    expect(rf_show($id, $staff)->json('data.allowed_actions'))->not->toContain('record_clinic_payment')
        ->and(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(35000));
});

it('puts the balance back when Finance voids a part-payment, and keeps the voided record', function () {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();
    $record = sd_record($staff, $id, ['amount_collected' => 35000, 'method' => 'CARD'])->assertCreated()->json('data.id');

    sd_void($record)->assertOk()->assertJsonPath('data.void_reason', 'WRONG_AMOUNT');

    expect(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(35000))
        ->and(rf_show($id, $staff)->json('data.desk_payments'))->toHaveCount(1)
        ->and(DB::table('clinic_payments')->where('id', $record)->value('voided_at'))->not->toBeNull()
        ->and(DB::table('clinic_payments')->count())->toBe(2);
    sd_void($record)->assertStatus(409)->assertJsonPath('reason_code', 'already_voided');
    sd_record($staff, $id, ['amount_collected' => 35000, 'method' => 'CASH'])->assertCreated();
});

it('does not let Finance void the desk record of a visit they booked (review book13a B-2)', function () {
    [$id, $staff] = sd_completed();
    $record = sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated()->json('data.id');
    [$finance, $headers] = admin_session(Role::FinanceOfficer);
    DB::table('appointments')->where('id', $id)->update(['booked_by_user_id' => $finance->id]);
    app('auth')->forgetGuards();

    $this->postJson("/api/v1/admin/clinic-payments/{$record}/void", ['reason' => 'WRONG_AMOUNT'], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');

    expect(DB::table('clinic_payments')->value('voided_at'))->toBeNull();
});

it('lists for Finance and the clinic\'s manager the records and the visits with money still to collect', function () {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'BANK_TRANSFER', 'reference' => 'BPI 991'])->assertCreated();
    [, $finance] = admin_session(Role::FinanceOfficer);
    $other = clinic_with_manager('Reyes Clinic')[2];
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $list = function (array $headers, string $view) {
        app('auth')->forgetGuards();

        return test()->getJson("/api/v1/admin/clinic-payments?view={$view}", $headers)->assertOk()->json('data');
    };

    foreach ([$finance, $manager] as $headers) {
        expect($list($headers, 'recorded')[0]['payment'])->toMatchArray(['kind' => 'SELF_PAY', 'method' => 'BANK_TRANSFER', 'reference' => 'BPI 991', 'amount_collected' => 10000, 'commission_amount' => 0])
            ->and($list($headers, 'balance_due'))->toHaveCount(1)
            ->and($list($headers, 'balance_due')[0]['appointment_id'])->toBe($id)
            ->and($list($headers, 'balance_due')[0]['desk'])->toBe(['amount_due' => 45000, 'amount_collected' => 10000, 'balance' => 35000])
            ->and($list($headers, 'missing'))->toBe([]);
    }
    expect($list($other, 'balance_due'))->toBe([])->and($list($other, 'recorded'))->toBe([]);

    sd_record($staff, $id, ['amount_collected' => 35000, 'method' => 'CASH'])->assertCreated();
    expect($list($finance, 'balance_due'))->toBe([]);
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    expect($list($finance, 'balance_due'))->toBe([]);
});

it('reads desk records with as many queries for several visits as for one', function (string $who) {
    [$first, $staff] = sd_completed();
    sd_record($staff, $first, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();
    $url = match ($who) {
        'the patient' => '/api/v1/appointments',
        'clinic staff' => "/api/v1/appointments?as=clinic&clinic_id={$this->clinicId}",
        default => '/api/v1/admin/clinic-payments?view=balance_due',
    };
    $reader = fn (array $current) => match ($who) {
        'the patient' => session_for(test()->patient),
        'clinic staff' => $current,
        default => clinic_member(test()->clinicId, Role::ClinicManager)[1],
    };
    $headers = $who === 'the patient' ? $this->headers : $reader($staff);
    $list = function () use ($url, $headers) {
        app('auth')->forgetGuards();
        test()->getJson($url, $headers)->assertOk();
    };
    $list();
    $this->freezeSecond();
    $list();
    $one = query_count($list);
    foreach ([1, 2] as $slot) {
        $this->travelTo(CarbonImmutable::parse("2027-03-03 1{$slot}:00", 'Asia/Manila')); // apart, so the sign-ins are not throttled
        $this->headers = session_for($this->patient);
        [$id, $by] = sd_completed('RESERVATION_FEE', $slot);
        sd_record($by, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();
    }
    $headers = $reader(clinic_member($this->clinicId, Role::ClinicStaff)[1]);
    $list = function () use ($url, $headers) {
        app('auth')->forgetGuards();
        test()->getJson($url, $headers)->assertOk()->assertJsonCount(3, 'data');
    };
    $list();
    $this->freezeSecond();
    $list();

    expect(query_count($list))->toBe($one);
})->with(['the patient', 'clinic staff', 'the manager\'s balance list']);
