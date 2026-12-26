<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Contracts\DoctorPayable;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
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

/*
 * Booking fees increment 10: the money that goes back comes from the terms the patient accepted, never from the clinic's settings of
 * today. A patient who cancels late or does not come loses the reservation fee at most (Q3); a cancel by the clinic or doctor returns
 * everything (the owner's rule).
 */

/** @param array<string, mixed> $values a rule of the doctor's own, over the platform's */
function bf_doctor_rule(array $values): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'DOCTOR', 'scope_id' => test()->doctor->id,
        'effective_from' => '2027-01-01 00:00:00+00', ...$values]);
}

/** A booking with its online money captured. */
function bf_paid(string $choice, int $slot = 0): string
{
    $id = rf_book($slot, $choice)['appointment'];
    rf_paid(rf_pay($id)->assertCreated()->json('data.id'), event: "evt_bf_{$slot}");

    return $id;
}

/** An hour before the visit of the first slot: after every deadline, and the sessions are new ones. */
function bf_late(string $at = '2027-03-08 08:00'): void
{
    test()->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));
    test()->headers = session_for(test()->patient);
}

function bf_staff(): array
{
    return clinic_member(test()->clinicId, Role::ClinicStaff)[1];
}

/** @return list<array{string, string, int}> */
function bf_refunds(): array
{
    return DB::table('refunds')->orderBy('id')->get(['reason_code', 'status', 'amount'])->map(fn (object $r) => [$r->reason_code, $r->status, (int) $r->amount])->all();
}

const BF_NO_FEE = ['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null];

it('says in the terms what a late cancel and a missed visit keep', function (array $rule, array $cancellation, array $noShow) {
    rf_policy($rule);

    $terms = rf_terms(rf_hold($this->slots[0]));

    expect($terms['cancellation'])->toBe($cancellation)->and($terms['no_show'])->toBe($noShow);
})->with([
    'a deadline' => [[], ['rule' => 'DEADLINE', 'free_cancellation_hours' => 24, 'free_cancel_until' => '2027-03-07T01:00:00Z', 'kept_after_deadline' => ['amount' => 20000, 'currency' => 'PHP']],
        ['late_grace_minutes' => 15, 'refund_percent' => 0, 'kept' => ['amount' => 20000, 'currency' => 'PHP']]],
    'free cancellation' => [['cancellation_rule' => 'FREE'], ['rule' => 'FREE', 'free_cancellation_hours' => 0, 'free_cancel_until' => '2027-03-08T01:00:00Z', 'kept_after_deadline' => ['amount' => 0, 'currency' => 'PHP']],
        ['late_grace_minutes' => 15, 'refund_percent' => 0, 'kept' => ['amount' => 20000, 'currency' => 'PHP']]],
    'a fee that is never returned' => [['cancellation_rule' => 'NON_REFUNDABLE'], ['rule' => 'NON_REFUNDABLE', 'free_cancellation_hours' => 24, 'free_cancel_until' => null, 'kept_after_deadline' => ['amount' => 20000, 'currency' => 'PHP']],
        ['late_grace_minutes' => 15, 'refund_percent' => 0, 'kept' => ['amount' => 20000, 'currency' => 'PHP']]],
    'no reservation fee' => [BF_NO_FEE, ['rule' => 'DEADLINE', 'free_cancellation_hours' => 24, 'free_cancel_until' => '2027-03-07T01:00:00Z', 'kept_after_deadline' => ['amount' => 0, 'currency' => 'PHP']],
        ['late_grace_minutes' => 15, 'refund_percent' => 0, 'kept' => ['amount' => 0, 'currency' => 'PHP']]],
]);

it('refuses a booking when the no-show refund or the late grace changed since the terms were read (review book5 A-2)', function (array $change, string $column) {
    rf_policy();
    $hold = rf_hold($this->slots[0]);
    $hash = rf_terms($hold)['terms_hash'];
    bf_doctor_rule($change);

    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => rf_terms($hold)['terms_hash']])->assertCreated();

    expect(DB::table('appointment_terms')->value($column))->toBe($change[$column]);
})->with([
    'the no-show refund' => [['noshow_refund_percent' => 50], 'noshow_refund_percent'],
    'the late grace' => [['late_grace_minutes' => 5], 'late_grace_minutes'],
]);

it('returns on a cancel what the accepted terms promised, the same as the preview said', function (array $rule, string $choice, string $who, string $when, string $eligibility, int $refund) {
    rf_policy($rule);
    $id = bf_paid($choice);
    // The platform's percentage for a doctor's cancel never lowers what the owner's rule returns.
    DB::statement("UPDATE appointments SET policy_snapshot = jsonb_set(policy_snapshot::jsonb, '{doctor_cancel_refund_percent}', '50') WHERE id = ?", [$id]);
    // What the clinic sets afterwards changes nothing.
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['cancellation_rule' => 'NON_REFUNDABLE', 'reservation_fee_amount' => 100, 'reservation_fee_type' => 'FIXED', 'reservation_fee_basis_points' => null, 'reservation_fee_deductible' => true]);
    if ($when === 'late') {
        bf_late();
    }
    if (in_array($who, ['patient', 'on request'], true)) {
        $preview = rf_show($id)->json('data.cancellation_preview');
        expect($preview['refund_eligibility'])->toBe($eligibility)
            ->and($preview['refund_request_amount'])->toBe($refund === 0 ? null : rf_money_of($refund));
    }
    [$headers, $reason] = match ($who) {
        'patient' => [$this->headers, 'OTHER'],
        'on request' => [bf_staff(), 'PATIENT_REQUEST'],
        'clinic' => [bf_staff(), 'CLINIC_CLOSED'],
        'doctor' => [session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user), 'DOCTOR_UNAVAILABLE'],
    };

    rf_act($headers, $id, 'cancel', ['reason' => $reason])->assertOk();

    $code = in_array($who, ['patient', 'on request'], true) ? 'PATIENT_CANCELLATION' : 'DOCTOR_CANCELLATION';
    expect(DB::table('appointments')->where('id', $id)->value('refund_eligibility'))->toBe($eligibility)
        ->and(bf_refunds())->toBe($refund === 0 ? [] : [[$code, 'REQUESTED', $refund]]);
})->with([
    'patient in time, fee only' => [[], 'RESERVATION_FEE', 'patient', 'early', 'FULL', 20000],
    'patient late, fee only' => [[], 'RESERVATION_FEE', 'patient', 'late', 'NONE', 0],
    'patient in time, all paid' => [[], 'FULL_ONLINE', 'patient', 'early', 'FULL', 65000],
    'patient late, all paid: the rest goes back' => [[], 'FULL_ONLINE', 'patient', 'late', 'PARTIAL', 45000],
    'staff for the patient, late' => [[], 'FULL_ONLINE', 'on request', 'late', 'PARTIAL', 45000],
    'clinic late, all paid' => [[], 'FULL_ONLINE', 'clinic', 'late', 'FULL', 65000],
    'clinic late, fee only' => [[], 'RESERVATION_FEE', 'clinic', 'late', 'FULL', 20000],
    'doctor late, all paid' => [[], 'FULL_ONLINE', 'doctor', 'late', 'FULL', 65000],
    'a percentage fee, patient late' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => 3333], 'FULL_ONLINE', 'patient', 'late', 'PARTIAL', 43336],
    'free cancellation, all paid, the hour before' => [['cancellation_rule' => 'FREE'], 'FULL_ONLINE', 'patient', 'late', 'FULL', 65000],
    'free cancellation, fee only, the hour before' => [['cancellation_rule' => 'FREE'], 'RESERVATION_FEE', 'patient', 'late', 'FULL', 20000],
    'fee never returned, all paid, days before' => [['cancellation_rule' => 'NON_REFUNDABLE'], 'FULL_ONLINE', 'patient', 'early', 'PARTIAL', 45000],
    'fee never returned, fee only, days before' => [['cancellation_rule' => 'NON_REFUNDABLE'], 'RESERVATION_FEE', 'patient', 'early', 'NONE', 0],
    'fee never returned, but the clinic cancels' => [['cancellation_rule' => 'NON_REFUNDABLE'], 'FULL_ONLINE', 'clinic', 'early', 'FULL', 65000],
    'no reservation fee, all paid, late' => [BF_NO_FEE, 'FULL_ONLINE', 'patient', 'late', 'FULL', 65000],
]);

it('returns everything while the booking is flagged for a change of the clinic, whatever the rule', function () {
    rf_policy(['cancellation_rule' => 'NON_REFUNDABLE']);
    $id = bf_paid('FULL_ONLINE');
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    bf_late();

    expect(rf_show($id)->json('data.cancellation_preview.refund_request_amount'))->toBe(rf_money_of(65000));
    rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk();

    expect(bf_refunds())->toBe([['PATIENT_CANCELLATION', 'REQUESTED', 65000]]);
});

it('shows as the free time of the preview only a time at which the money changes', function (array $rule, ?string $until) {
    rf_policy($rule);
    $id = bf_paid('FULL_ONLINE');

    expect(rf_show($id)->json('data.cancellation_preview.free_cancel_until'))->toBe($until);
})->with([
    'a deadline' => [[], '2027-03-07T01:00:00Z'],
    'free cancellation: the start' => [['cancellation_rule' => 'FREE'], '2027-03-08T01:00:00Z'],
    'a fee never returned: none' => [['cancellation_rule' => 'NON_REFUNDABLE'], null],
    'nothing to keep: the start' => [BF_NO_FEE, '2027-03-08T01:00:00Z'],
]);

it('returns for a missed visit what the accepted terms promised', function (array $rule, int $percent, string $choice, string $eligibility, int $refund) {
    rf_policy($rule);
    bf_doctor_rule(['noshow_refund_percent' => $percent]);
    $id = bf_paid($choice);
    bf_late('2027-03-08 10:00');

    rf_act(bf_staff(), $id, 'no-show')->assertOk();

    expect(DB::table('appointments')->value('refund_eligibility'))->toBe($eligibility)
        ->and(bf_refunds())->toBe($refund === 0 ? [] : [['PATIENT_NO_SHOW', 'REQUESTED', $refund]])
        ->and(rf_money($id)['due_at_clinic'])->toBe(0);
})->with([
    'fee only' => [[], 0, 'RESERVATION_FEE', 'NONE', 0],
    'all paid: the rest goes back' => [[], 0, 'FULL_ONLINE', 'PARTIAL', 45000],
    'half of the fee back, fee only' => [[], 50, 'RESERVATION_FEE', 'PARTIAL', 10000],
    'half of the fee back, all paid' => [[], 50, 'FULL_ONLINE', 'PARTIAL', 55000],
    'all of the fee back' => [[], 100, 'FULL_ONLINE', 'FULL', 65000],
    'a third of an odd fee, rounded down' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_amount' => null, 'reservation_fee_basis_points' => 3333], 33, 'FULL_ONLINE', 'PARTIAL', 50485],
    'free cancellation says nothing about not coming' => [['cancellation_rule' => 'FREE'], 0, 'RESERVATION_FEE', 'NONE', 0],
    'no reservation fee' => [BF_NO_FEE, 0, 'FULL_ONLINE', 'FULL', 65000],
]);

it('records a no-show after the late grace the patient accepted', function () {
    rf_policy();
    bf_doctor_rule(['late_grace_minutes' => 5]);
    $id = bf_paid('RESERVATION_FEE');
    DB::table('scheduling_policies')->where('scope_type', 'DOCTOR')->update(['late_grace_minutes' => 60]);
    $staff = function (string $at) {
        bf_late($at);

        return bf_staff();
    };

    rf_act($staff('2027-03-08 09:04'), $id, 'no-show')->assertStatus(409)->assertJsonPath('reason_code', 'within_grace');
    rf_act($staff('2027-03-08 09:06'), $id, 'no-show')->assertOk();
});

/** A booking accepted before increment 10: its terms record says nothing about a missed visit. */
function bf_old_booking(): string
{
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    $hold = rf_hold(test()->slots[0]);
    $id = rf_post($hold)->assertCreated()->json('data.id');
    rf_paid(rf_pay($id)->assertCreated()->json('data.id'));
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    DB::table('appointment_terms')->insert(['appointment_id' => $id, 'consultation_fee' => 65000, 'reservation_fee' => 20000, 'deductible' => true, 'total_due' => 65000,
        'online_due' => 65000, 'currency' => 'PHP', 'payment_choice' => 'FULL_ONLINE', 'approval_mode' => 'AUTO', 'cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 24, 'policy_ids' => '[]']);

    return $id;
}

it('keeps for a booking accepted before this the outcome it was promised', function (string $event, ?string $eligibility, int $refund) {
    $id = bf_old_booking();
    DB::statement("UPDATE appointments SET policy_snapshot = jsonb_set(jsonb_set(policy_snapshot::jsonb, '{doctor_cancel_refund_percent}', '50'), '{noshow_refund_percent}', '0') WHERE id = ?", [$id]);
    bf_late($event === 'no-show' ? '2027-03-08 10:00' : '2027-03-08 08:00');

    match ($event) {
        'patient' => rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk(),
        'no-show' => rf_act(bf_staff(), $id, 'no-show')->assertOk(),
        // Above every setting and every record: the clinic cancels, everything goes back.
        'clinic' => rf_act(bf_staff(), $id, 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk(),
    };

    expect(DB::table('appointments')->value('refund_eligibility'))->toBe($eligibility)
        ->and(array_map(fn (array $r) => $r[2], bf_refunds()))->toBe($refund === 0 ? [] : [$refund]);
})->with([
    'patient late' => ['patient', 'NONE', 0],
    'no-show' => ['no-show', 'NONE', 0],
    'clinic' => ['clinic', 'FULL', 65000],
]);

it('returns the commission with the part refunded and leaves the doctor the rest of the fee', function (string $event) {
    rf_rate(1000);
    rf_policy();
    $id = bf_paid('FULL_ONLINE');
    bf_late($event === 'no-show' ? '2027-03-08 10:00' : '2027-03-08 08:00');
    $event === 'no-show' ? rf_act(bf_staff(), $id, 'no-show')->assertOk() : rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk();
    $held = fn () => app(DoctorPayable::class)->withdrawable($this->doctor->id, 'PHP', CarbonImmutable::now()->addMinute());
    // An entitlement waiting for Finance is never paid out.
    expect($held())->toBe(0);
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/admin/refunds/'.DB::table('refunds')->value('id').'/approve', ['reason' => 'Checked the booking'], [...$finance, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    $net = DB::table('financial_ledger')->selectRaw("account_type, SUM(CASE WHEN direction = 'C' THEN amount ELSE -amount END)::bigint AS net")->groupBy('account_type')->pluck('net', 'account_type');
    expect(DB::table('refunds')->value('status'))->toBe('SUCCEEDED')->and((int) $net['DOCTOR_PAYABLE'])->toBe(18000)->and((int) $net['PLATFORM_COMMISSION'])->toBe(2000)
        ->and((int) $net['REFUND_PAYABLE'])->toBe(0)->and((int) $net->sum())->toBe(0)->and($held())->toBe(18000);
})->with(['cancel', 'no-show']);

it('shows Finance on a refund that the reservation fee was waived (review book12 N-6)', function () {
    rf_policy();
    $case = rf_book();
    $payment = rf_pay($case['appointment'])->assertCreated()->json('data.id');
    rf_waive($this->manager, $case['appointment'])->assertOk();
    rf_paid($payment);
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    $row = $this->getJson('/api/v1/admin/refunds', $finance)->assertOk()->json('data.0');

    expect($row['system_note'])->toBe('DUPLICATE_PAYMENT')
        ->and($row['fee_waiver'])->toBe(['source' => 'STAFF', 'reason_code' => 'GOODWILL', 'amount_waived' => rf_money_of(20000)]);
});

it('lets the application neither delete a refund nor change its amount, payment or reason (review book9 N-2)', function (string $write) {
    rf_policy();
    $id = bf_paid('RESERVATION_FEE');
    rf_act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk();
    $refunds = fn () => DB::table('refunds');
    $before = (array) $refunds()->first();

    // The check waits for the commit; asking for it now is what a commit does.
    expect(fn () => DB::transaction(function () use ($write, $refunds) {
        match ($write) {
            'delete' => $refunds()->delete(),
            'amount' => $refunds()->update(['amount' => 1]),
            'currency' => $refunds()->update(['currency' => 'USD']),
            'payment' => $refunds()->update(['payment_id' => (string) Str::uuid7()]),
            'reason' => $refunds()->update(['reason_code' => 'ADMIN']),
            'truncate' => DB::statement('TRUNCATE refunds CASCADE'),
        };
        DB::statement('SET CONSTRAINTS refunds_are_permanent IMMEDIATE');
    }))->toThrow(QueryException::class);

    expect((array) $refunds()->first())->toBe($before);
})->with(['delete', 'amount', 'currency', 'payment', 'reason', 'truncate']);

/** The clinic proposes the sixth Monday time for the booking; the patient's session is new. */
function bf_propose(string $id, string $at = '2027-03-07 12:00'): array
{
    bf_late($at);

    return rf_act(bf_staff(), $id, 'reschedule-proposals', ['slot_id' => test()->slots[5]])->assertCreated()->json('data.reschedule_proposal');
}

function bf_accept(string $id, array $proposal): void
{
    rf_act(test()->headers, $id, "reschedule-proposals/{$proposal['id']}/accept")->assertOk();
}

it('says a new time can be cancelled for free where nothing is ever kept (review book10 R-1)', function (array $rule) {
    rf_policy($rule);
    $id = bf_paid('FULL_ONLINE');
    $proposal = bf_propose($id);

    expect($proposal['free_cancel_until_if_accepted'])->toBe($proposal['starts_at']);
    bf_accept($id, $proposal);
    expect(rf_show($id)->json('data.cancellation_preview.free_cancel_until'))->toBe($proposal['starts_at']);
})->with(['no reservation fee' => [BF_NO_FEE], 'free cancellation' => [['cancellation_rule' => 'FREE']]]);

it('says what a proposed time would keep once accepted, the same as the preview then says (review book10 R-2)', function (array $rule, bool $flagged, int $kept) {
    rf_policy($rule);
    $id = bf_paid('FULL_ONLINE');
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => $flagged]);
    $proposal = bf_propose($id);

    expect(rf_show($id)->json('data.reschedule_proposal.kept_if_accepted'))->toBe(rf_money_of($kept));
    bf_accept($id, $proposal);
    // Asked after the new deadline, so that what is kept shows.
    bf_late('2027-03-08 11:00');
    expect(rf_show($id)->json('data.cancellation_preview.refund_request_amount'))->toBe(rf_money_of(65000 - $kept));
})->with([
    'never returned, flagged' => [['cancellation_rule' => 'NON_REFUNDABLE'], true, 20000],
    'a deadline' => [[], false, 20000],
    'free cancellation' => [['cancellation_rule' => 'FREE'], false, 0],
    'no reservation fee' => [BF_NO_FEE, false, 0],
]);

it('names no kept amount where no terms about it were accepted', function () {
    $id = bf_old_booking();
    bf_propose($id);
    $proposal = rf_show($id)->json('data.reschedule_proposal');

    expect($proposal)->toHaveKey('free_cancel_until_if_accepted')->not->toHaveKey('kept_if_accepted');
});

it('gives the kept amount only to who may see the payment of the visit', function () {
    rf_policy();
    $id = bf_paid('FULL_ONLINE');
    bf_late('2027-03-07 12:00');
    $doctor = session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user);
    $proposal = rf_act($doctor, $id, 'reschedule-proposals', ['slot_id' => $this->slots[5]])->assertCreated()->json('data.reschedule_proposal');
    $seen = fn (array $headers) => [rf_show($id, $headers)->json('data.paid_online') === null, rf_show($id, $headers)->json('data.reschedule_proposal.kept_if_accepted')];

    // The answer to the doctor's own proposal and every later read hide it exactly where the other payment fields are hidden.
    expect($proposal['kept_if_accepted'])->toBe(rf_money_of(20000))
        ->and($seen($this->headers))->toBe([false, rf_money_of(20000)])
        ->and($seen($doctor))->toBe([false, rf_money_of(20000)]);
    [$hidden, $kept] = $seen(bf_staff());
    expect($kept === null)->toBe($hidden);
});

it('returns everything for a missed visit that is flagged (review book10 R-4)', function () {
    rf_policy();
    $id = bf_paid('FULL_ONLINE');
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    bf_late('2027-03-08 10:00');

    rf_act(bf_staff(), $id, 'no-show')->assertOk();

    expect(bf_refunds())->toBe([['PATIENT_NO_SHOW', 'REQUESTED', 65000]]);
});

it('refuses the terms read before the cancellation rule changed (review book10 R-4)', function () {
    rf_policy();
    $hold = rf_hold($this->slots[0]);
    $hash = rf_terms($hold)['terms_hash'];
    // Nothing else moves: the deadline's hours and every amount stay as read.
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['cancellation_rule' => 'NON_REFUNDABLE']);

    rf_post($hold, ['payment_choice' => 'RESERVATION_FEE', 'accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');

    expect(DB::table('appointments')->count())->toBe(0);
});

it('tells Finance that a clinic\'s cancel under accepted terms returns everything (review book10 R-4)', function () {
    rf_policy();
    $id = bf_paid('FULL_ONLINE');
    DB::statement("UPDATE appointments SET policy_snapshot = jsonb_set(policy_snapshot::jsonb, '{doctor_cancel_refund_percent}', '50') WHERE id = ?", [$id]);
    rf_act(bf_staff(), $id, 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk();
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/admin/refunds', $finance)->assertOk()->assertJsonPath('data.0.refund_percent', 100);
});

it('gives no free time for a proposed time where the fee is never returned (review book10 R-4)', function () {
    rf_policy(['cancellation_rule' => 'NON_REFUNDABLE']);
    $id = bf_paid('FULL_ONLINE');
    bf_propose($id);

    expect(rf_show($id)->json('data.reschedule_proposal'))->toHaveKey('free_cancel_until_if_accepted')
        ->and(rf_show($id)->json('data.reschedule_proposal.free_cancel_until_if_accepted'))->toBeNull();
});

it('returns the same on a flagged visit after the start, whichever word the staff choose (review book10 R-3)', function (string $action, array $body, string $code) {
    rf_policy();
    $id = bf_paid('FULL_ONLINE');
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    bf_late('2027-03-08 10:00');

    rf_act(bf_staff(), $id, $action, $body)->assertOk();

    expect(DB::table('appointments')->value('refund_eligibility'))->toBe('FULL')->and(bf_refunds())->toBe([[$code, 'REQUESTED', 65000]]);
})->with([
    'a missed visit' => ['no-show', [], 'PATIENT_NO_SHOW'],
    'a cancel on the patient\'s request' => ['cancel', ['reason' => 'PATIENT_REQUEST'], 'PATIENT_CANCELLATION'],
    'a cancel by the clinic' => ['cancel', ['reason' => 'CLINIC_CLOSED'], 'DOCTOR_CANCELLATION'],
]);

/* Booking fees increment 14 (1): a desk payment names the rest its form showed, so two people cannot record the same money twice. */

it('records nothing when the rest has changed since the form showed it', function () {
    [$id, $staff] = sd_completed();
    $record = fn (int $amount, int $expected) => sd_record($staff, $id, ['amount_collected' => $amount, 'method' => 'CASH', 'expected_balance' => $expected]);
    $record(10000, 45000)->assertCreated();

    // A second person who opened the form before that one records the same money.
    $record(10000, 45000)->assertStatus(409)->assertJsonPath('reason_code', 'balance_changed');
    expect(DB::table('clinic_payments')->count())->toBe(1);

    $record(35000, 35000)->assertCreated();
    // Also where nothing is left: the rest changed, which says more than that all of it is recorded.
    $record(100, 35000)->assertStatus(409)->assertJsonPath('reason_code', 'balance_changed');
    $record(100, 0)->assertStatus(409)->assertJsonPath('reason_code', 'already_recorded');
    expect(DB::table('clinic_payments')->count())->toBe(2)->and(DB::table('audit_logs')->where('action', 'clinic_payments.recorded')->count())->toBe(2);
});

it('takes a desk payment of an older client, which names no rest, as before', function () {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();

    sd_record($staff, $id, ['amount_collected' => 10000, 'method' => 'CASH'])->assertCreated();

    expect(DB::table('clinic_payments')->sum('amount_collected'))->toEqual(20000);
});

it('answers the replay of a recorded desk payment, though the rest has changed by then', function () {
    [$id, $staff] = sd_completed();
    $key = (string) Str::uuid7();
    $body = ['amount_collected' => 10000, 'method' => 'CASH', 'expected_balance' => 45000];
    $first = sd_record($staff, $id, $body, $key)->assertCreated()->json('data.id');

    sd_record($staff, $id, $body, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first);
});

it('refuses a rest that is no amount', function (mixed $expected) {
    [$id, $staff] = sd_completed();

    sd_record($staff, $id, ['amount_collected' => 100, 'method' => 'CASH', 'expected_balance' => $expected])->assertStatus(422)->assertJsonValidationErrorFor('expected_balance');
})->with([-1, 'all', 1.5]);

/*
 * Booking fees increment 14 (2): the discount the law gives a senior citizen or a person with disability, so that what a completed visit
 * still owes at the clinic can be closed. Not a payment. The server calculates no percentage, and asks no ID number, name or health detail.
 */

/** @param array<string, mixed> $body */
function ld_record(array $headers, string $id, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/lawful-discount", ['kind' => 'SENIOR_CITIZEN', 'amount' => 9000, 'id_checked' => true, ...$body],
        [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function ld_void(string $discountId, ?array $headers = null, string $reason = 'WRONG_AMOUNT'): TestResponse
{
    $headers ??= admin_session(Role::FinanceOfficer)[1];
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/admin/clinic-discounts/{$discountId}/void", ['reason' => $reason], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

it('takes a lawful discount off what a completed visit still owes, as no payment', function (string $kind) {
    rf_rate(1000);
    [$id, $staff] = sd_completed();
    $ledger = rf_ledger();
    expect(rf_show($id, $staff)->json('data.allowed_actions'))->toContain('record_lawful_discount');

    ld_record($staff, $id, ['kind' => $kind])->assertCreated()
        ->assertJsonPath('data.appointment_id', $id)->assertJsonPath('data.kind', $kind)->assertJsonPath('data.amount', 9000)
        ->assertJsonPath('data.currency', 'PHP')->assertJsonPath('data.voided_at', null);

    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $doctor = session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user);
    foreach (['patient' => $this->headers, 'staff' => $staff, 'manager' => $manager, 'doctor' => $doctor] as $who => $headers) {
        $data = rf_show($id, $headers)->json('data');
        expect($data['due_at_clinic'])->toBe(rf_money_of(36000), $who)->and($data['discounted_at_clinic'])->toBe(rf_money_of(9000))
            ->and($data)->not->toHaveKey('paid_at_clinic')->and($data['clinic_payment'])->toBeNull()
            // The kind says something about the patient's health or age: the doctor sees the money only.
            ->and(array_key_exists('lawful_discount', $data))->toBe($who !== 'doctor', $who);
    }
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/appointments', $this->headers)->assertOk()->assertJsonPath('data.0.due_at_clinic.amount', 36000)->assertJsonPath('data.0.discounted_at_clinic.amount', 9000);
    $payment = DB::table('payments')->value('id');
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/payments/{$payment}", $this->headers)->assertOk()->assertJsonPath('data.due_at_clinic.amount', 36000);

    // The rest falls; what was collected, the postings and the commission stay as they were.
    expect(rf_ledger())->toBe($ledger)->and(DB::table('clinic_payments')->count())->toBe(0);
    sd_record($staff, $id, ['amount_collected' => 36001, 'method' => 'CASH'])->assertStatus(422);
    sd_record($staff, $id, ['amount_collected' => 36000, 'method' => 'CASH', 'expected_balance' => 36000])->assertCreated();
    expect(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(0))->and(rf_show($id, $staff)->json('data.paid_at_clinic'))->toBe(rf_money_of(36000));

    $audit = DB::table('audit_logs')->where('action', 'clinic_discounts.recorded')->sole();
    expect(json_decode($audit->changes, true))->toEqualCanonicalizing(['appointment_id' => $id, 'kind' => $kind, 'amount' => 9000, 'id_checked' => true]);
})->with(['SENIOR_CITIZEN', 'PWD']);

it('closes the whole rest with a lawful discount, so the visit leaves the list of money to collect', function () {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 36000, 'method' => 'CASH'])->assertCreated();
    [, $finance] = admin_session(Role::FinanceOfficer);
    $list = function () use ($finance) {
        app('auth')->forgetGuards();

        return test()->getJson('/api/v1/admin/clinic-payments?view=balance_due', $finance)->assertOk()->json('data');
    };
    ld_record($staff, $id, ['amount' => 8999])->assertCreated();
    expect($list()[0]['desk'])->toBe(['amount_due' => 45000, 'amount_collected' => 36000, 'discounted' => 8999, 'balance' => 1]);

    sd_record($staff, $id, ['amount_collected' => 1, 'method' => 'CASH'])->assertCreated();

    expect($list())->toBe([])->and(rf_show($id, $staff)->json('data.allowed_actions'))->not->toContain('record_clinic_payment')->not->toContain('record_lawful_discount');
    sd_record($staff, $id, ['amount_collected' => 1, 'method' => 'CASH'])->assertStatus(409)->assertJsonPath('reason_code', 'already_recorded');
});

it('refuses a lawful discount that is more than the rest, or says too little', function (array $body, string $field) {
    [$id, $staff] = sd_completed();
    sd_record($staff, $id, ['amount_collected' => 40000, 'method' => 'CASH'])->assertCreated();

    ld_record($staff, $id, ['amount' => 1000, ...$body])->assertStatus(422)->assertJsonValidationErrorFor($field);

    expect(DB::table('clinic_discounts')->count())->toBe(0);
})->with([
    'more than the rest' => [['amount' => 5001], 'amount'],
    'nothing' => [['amount' => 0], 'amount'],
    'another discount' => [['kind' => 'CLINIC_DISCOUNT'], 'kind'],
    'the ID not checked' => [['id_checked' => false], 'id_checked'],
]);

it('records one lawful discount a visit until Finance voids it', function () {
    [$id, $staff] = sd_completed();
    $key = (string) Str::uuid7();
    $first = ld_record($staff, $id, key: $key)->assertCreated()->json('data.id');
    ld_record($staff, $id, key: $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first);

    ld_record($staff, $id, ['kind' => 'PWD', 'amount' => 100])->assertStatus(409)->assertJsonPath('reason_code', 'already_recorded');
    expect(rf_show($id, $staff)->json('data.allowed_actions'))->not->toContain('record_lawful_discount');

    ld_void($first)->assertOk()->assertJsonPath('data.void_reason', 'WRONG_AMOUNT');

    expect(rf_show($id, $staff)->json('data.due_at_clinic'))->toBe(rf_money_of(45000))->and(rf_show($id, $staff)->json('data'))->not->toHaveKey('discounted_at_clinic')
        ->and(DB::table('audit_logs')->where('action', 'clinic_discounts.voided')->count())->toBe(1);
    ld_void($first)->assertStatus(409)->assertJsonPath('reason_code', 'already_voided');
    ld_record($staff, $id, ['amount' => 100])->assertCreated();
    expect(DB::table('clinic_discounts')->count())->toBe(2);
});

it('lets only a member of the visit\'s location record a lawful discount, and nobody who booked it', function () {
    [$id, $staff] = sd_completed();
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $elsewhere = add_location($this->clinicId, tap($manager, fn () => app('auth')->forgetGuards()));

    ld_record($this->headers, $id)->assertForbidden();
    ld_record(session_for(DoctorProfile::query()->findOrFail($this->doctor->id)->user), $id)->assertForbidden();
    ld_record(clinic_member($this->clinicId, Role::ClinicStaff, $elsewhere)[1], $id)->assertNotFound();
    ld_record(session_for(patient_account()), $id)->assertNotFound();
    ld_record(admin_session(Role::FinanceOfficer)[1], $id)->assertNotFound();
    [$booker, $bookerHeaders] = clinic_member($this->clinicId, Role::ClinicManager);
    DB::table('appointments')->where('id', $id)->update(['booked_by_user_id' => $booker->id]);
    ld_record($bookerHeaders, $id)->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
    expect(rf_show($id, $bookerHeaders)->json('data.allowed_actions'))->not->toContain('record_lawful_discount')->and(DB::table('clinic_discounts')->count())->toBe(0);

    ld_record($staff, $id)->assertCreated();
});

it('lets Finance alone void a lawful discount, never one they are part of', function () {
    [$id, $staff] = sd_completed();
    $discount = ld_record($staff, $id)->assertCreated()->json('data.id');
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];

    ld_void($discount, $staff)->assertForbidden();
    ld_void($discount, $manager)->assertForbidden();
    ld_void($discount, admin_session(Role::FinanceOfficer, stepUp: false)[1])->assertUnauthorized();
    [$finance, $headers] = admin_session(Role::FinanceOfficer);
    DB::table('appointments')->where('id', $id)->update(['booked_by_user_id' => $finance->id]);
    ld_void($discount, $headers)->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
    ld_void((string) Str::uuid7())->assertNotFound();
    ld_void($discount, reason: 'CLINIC_REFUNDED')->assertStatus(422);

    expect(DB::table('clinic_discounts')->value('voided_at'))->toBeNull();
});

it('takes no lawful discount before the visit is completed, where nothing is due at the clinic, or with the switch off', function () {
    rf_policy();
    $open = rf_confirmed()['appointment'];
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    ld_record($staff, $open)->assertStatus(409)->assertJsonPath('reason_code', 'visit_not_completed');

    [$online, $staff] = sd_completed('FULL_ONLINE', 1);
    ld_record($staff, $online)->assertStatus(409)->assertJsonPath('reason_code', 'nothing_to_pay');

    $this->travelTo(CarbonImmutable::parse('2027-03-03 12:00', 'Asia/Manila')); // the next slot is still ahead
    $this->headers = session_for($this->patient);
    [$id, $staff] = sd_completed('RESERVATION_FEE', 2);
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    ld_record($staff, $id)->assertNotFound();
    expect(rf_show($id, $staff)->json('data.allowed_actions'))->not->toContain('record_lawful_discount')->and(DB::table('clinic_discounts')->count())->toBe(0);
});

it('lists lawful discounts for Finance and the clinic\'s manager, newest first', function () {
    [$id, $staff] = sd_completed();
    $first = ld_record($staff, $id)->assertCreated()->json('data.id');
    ld_void($first)->assertOk();
    $this->travel(1)->minutes();
    $second = ld_record($staff, $id, ['kind' => 'PWD', 'amount' => 100])->assertCreated()->json('data.id');
    [, $finance] = admin_session(Role::FinanceOfficer);
    $other = clinic_with_manager('Reyes Clinic')[2];
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $list = function (array $headers) {
        app('auth')->forgetGuards();

        return test()->getJson('/api/v1/admin/clinic-discounts', $headers);
    };

    foreach ([$finance, $manager] as $headers) {
        $list($headers)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.discount.id', $second)->assertJsonPath('data.1.discount.id', $first)
            ->assertJsonPath('data.1.discount.void_reason', 'WRONG_AMOUNT');
    }
    $list($other)->assertOk()->assertJsonPath('meta.total', 0);
    $list($this->headers)->assertForbidden();
    $list($staff)->assertForbidden();
});
