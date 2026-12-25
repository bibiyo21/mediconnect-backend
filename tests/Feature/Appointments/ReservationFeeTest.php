<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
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

it('does not list these amounts for a booking paid in full online', function () {
    rf_policy();
    $case = rf_book(0, 'FULL_ONLINE');
    rf_pay($case['appointment'])->assertCreated()->assertJsonPath('data.amount.amount', 65000)->assertJsonMissingPath('data.due_at_clinic');

    expect(rf_show($case['appointment'])->json('data'))->not->toHaveKey('paid_online')->not->toHaveKey('due_online')->not->toHaveKey('due_at_clinic');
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
