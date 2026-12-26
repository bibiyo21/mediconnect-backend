<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Jobs\ExpireUnansweredBookings;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Jobs\ReconcilePayments;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 9 (docs/decisions/booking-fees-design.md sections 3, 4, 6 and 8, Q4 = A): a booking paid online at a clinic that
 * approves by hand waits for the clinic. Declined, unanswered or withdrawn, all the money goes back by itself, once. The races and the
 * database guard need commits and are in tests/Concurrency.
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
    $shift = ['day_of_week' => 1, 'doctor_service_mode_id' => $paid, 'starts_at' => '09:00', 'ends_at' => '13:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    // 09:00, 09:25, 09:50, 10:15 and on.
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->pluck('id')->all();
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId,
        'effective_from' => '2027-01-01 00:00:00+00', 'approval_mode' => 'MANUAL', 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]);
    DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->whereNull('effective_until')->update(['effective_until' => '2027-03-02 00:00:00+00']);
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'rate_basis_points' => 1000, 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2027-03-02 00:00:00+00']);
});

function pa_at(string $local): void
{
    test()->travelTo(CarbonImmutable::parse($local, 'Asia/Manila'));
    test()->headers = session_for(test()->patient);
    test()->manager = clinic_member(test()->clinicId, Role::ClinicManager)[1];
}

function pa_hold(int $slot, ?array $headers = null): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => test()->slots[$slot]], [...($headers ?? test()->headers), 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

/** @return array<string, mixed> */
function pa_terms(string $hold): array
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms", test()->headers)->assertOk()->json('data');
}

/** A booking made through the terms; returns its id. */
function pa_book(int $slot = 0, string $choice = 'RESERVATION_FEE'): string
{
    $hold = pa_hold($slot);
    $hash = pa_terms($hold)['terms_hash'];
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', 'payment_choice' => $choice, 'accepted_terms' => $hash],
        [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
}

function pa_start(string $appointment, string $method = 'GCASH'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $appointment, 'method' => $method],
        [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

function pa_provider(string $payment): string
{
    return (string) DB::table('payments')->where('id', $payment)->value('provider_payment_id');
}

/** $amount other than the payment's own is money set aside for Finance. */
function pa_capture(string $payment, ?int $amount = null): void
{
    fake_gateway()->settle(pa_provider($payment), PaymentStatus::Paid, $amount);
    post_webhook(...fake_gateway()->webhook(pa_provider($payment), 'payment.paid', 'evt_'.Str::random(8)))->assertOk();
}

/** @return array{appointment: string, payment: string} a paid booking that waits for the clinic */
function pa_waiting(int $slot = 0, string $choice = 'RESERVATION_FEE'): array
{
    $appointment = pa_book($slot, $choice);
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    pa_capture($payment);
    expect(pa_status($appointment))->toBe('PENDING_CONFIRMATION');

    return ['appointment' => $appointment, 'payment' => $payment];
}

function pa_status(string $appointment): string
{
    return (string) DB::table('appointments')->where('id', $appointment)->value('status');
}

function pa_get(string $url, ?array $headers = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson($url, $headers ?? test()->headers)->assertOk();
}

function pa_act(array $headers, string $appointment, string $action, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$appointment}/{$action}", $body, [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

function pa_local(string $appointment, string $column = 'confirm_by'): ?string
{
    $value = DB::table('appointments')->where('id', $appointment)->value($column);

    return $value === null ? null : CarbonImmutable::parse($value)->setTimezone('Asia/Manila')->format('Y-m-d H:i');
}

/** @return list<array<string, mixed>> */
function pa_refunds(): array
{
    return DB::table('refunds')->orderBy('id')->get(['reason_code', 'status', 'amount'])->map(fn (object $r) => (array) $r)->all();
}

/** @return array<string, int> account => net of debits less credits, zero accounts left out */
function pa_net(): array
{
    return DB::table('financial_ledger')->groupBy('account_type')->orderBy('account_type')
        ->selectRaw("account_type, sum(CASE WHEN direction = 'D' THEN amount ELSE -amount END)::bigint AS net")->get()
        ->filter(fn (object $r) => (int) $r->net !== 0)->mapWithKeys(fn (object $r) => [$r->account_type => (int) $r->net])->all();
}

/** @return list<string> the bodies of the user's notices about the appointment */
function pa_notices(string $userId): array
{
    return DB::table('notifications')->where('notifiable_id', $userId)->orderBy('created_at')->orderBy('id')->pluck('data')->map(fn ($data) => (string) json_decode((string) $data)->body)->all();
}

it('says that the clinic approves, for every way to pay', function (bool $fee) {
    if (! $fee) {
        DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null]);
    }

    $terms = pa_terms(pa_hold(0));

    expect($terms['approval_mode'])->toBe('MANUAL')
        ->and(array_column($terms['payment_options'], 'approval_mode', 'choice'))->toBe($fee ? ['RESERVATION_FEE' => 'MANUAL', 'FULL_ONLINE' => 'MANUAL'] : ['CLINIC' => 'MANUAL', 'FULL_ONLINE' => 'MANUAL']);
})->with([true, false]);

it('waits for the clinic once the payment is captured, the clock starting then', function (string $choice, int $online) {
    $appointment = pa_book(0, $choice);
    expect(pa_status($appointment))->toBe('PENDING_PAYMENT')->and(pa_local($appointment))->toBeNull()
        ->and(DB::table('appointment_terms')->value('approval_mode'))->toBe('MANUAL');
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    $this->travel(5)->minutes();

    pa_capture($payment);

    expect(pa_status($appointment))->toBe('PENDING_CONFIRMATION')
        ->and(pa_local($appointment))->toBe('2027-03-04 10:05')
        ->and(DB::table('appointment_slot_reservations')->where('appointment_id', $appointment)->value('status'))->toBe('CONVERTED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        // The money is the doctor's less commission from the capture on; nothing is returned unless the clinic does not approve.
        ->and(pa_net())->toBe(['DOCTOR_PAYABLE' => -($online - intdiv($online, 10)), 'GATEWAY_CLEARING' => $online, 'PLATFORM_COMMISSION' => -intdiv($online, 10)])
        ->and(pa_refunds())->toBe([]);
    $data = pa_get("/api/v1/appointments/{$appointment}")->json('data');
    expect($data['status'])->toBe('PENDING_CONFIRMATION')->and($data['confirm_by'])->toBe('2027-03-04T02:05:00Z')
        ->and($data['paid_online']['amount'])->toBe($online)->and($data['due_online']['amount'])->toBe(0)->and($data['due_at_clinic']['amount'])->toBe(65000 - $online)
        ->and($data['allowed_actions'])->toBe(['cancel']);
    expect(pa_notices($this->patient->id))->toContain('Your payment was received and your request was sent to the clinic. It is not confirmed until the clinic approves it.');
    expect(pa_get("/api/v1/appointments/awaiting-answer?clinic_id={$this->clinicId}", $this->manager)->json('data.appointments.0.id'))->toBe($appointment);
})->with([['RESERVATION_FEE', 20000], ['FULL_ONLINE', 65000]]);

it('confirms on approval and keeps the money, and the normal cancellation rules apply from then', function () {
    ['appointment' => $appointment] = pa_waiting();

    pa_act($this->manager, $appointment, 'approve')->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

    expect(pa_refunds())->toBe([])->and(pa_get("/api/v1/appointments/{$appointment}")->json('data.allowed_actions'))->not->toContain('reschedule');
    pa_at('2027-03-08 08:00'); // inside the free-cancel deadline
    pa_act($this->headers, $appointment, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');
    expect(pa_refunds())->toBe([]);
});

it('returns all of the money by itself, once, when the booking ends without approval', function (string $end, string $status, string $choice, int $online) {
    // Booked on Sunday evening, past the free-cancel deadline of a Monday visit: while it waits, that deadline does not count.
    pa_at('2027-03-07 18:00');
    ['appointment' => $appointment, 'payment' => $payment] = pa_waiting(3, $choice);

    match ($end) {
        'declined' => pa_act($this->manager, $appointment, 'decline')->assertOk(),
        'not answered' => [pa_at('2027-03-08 09:15'), app()->call([new ExpireUnansweredBookings, 'handle'])],
        'the patient cancels' => pa_act($this->headers, $appointment, 'cancel', ['reason' => 'OTHER', 'expected_refund' => 'FULL'])->assertOk(),
        'the clinic cancels' => pa_act($this->manager, $appointment, 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk(),
        'staff record the patient asking' => pa_act($this->manager, $appointment, 'cancel', ['reason' => 'PATIENT_REQUEST'])->assertOk(),
    };

    expect(pa_status($appointment))->toBe($status)
        ->and(pa_refunds())->toBe([['reason_code' => 'BOOKING_NOT_APPROVED', 'status' => 'SUCCEEDED', 'amount' => $online]])
        ->and(DB::table('refunds')->value('approved_by'))->toBeNull()
        ->and(DB::table('payments')->where('id', $payment)->value('status'))->toBe('REFUNDED')
        ->and(fake_gateway()->refundsOf(pa_provider($payment)))->toBe([$online])
        // The commission went back with it: every account is even again.
        ->and(pa_net())->toBe([])
        ->and(DB::table('appointments')->value('refund_eligibility'))->toBe('FULL')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[3])->value('status'))->toBe('OPEN')
        ->and(pa_notices($this->patient->id))->toContain('Your booking ended before the clinic approved it. The full amount you paid will be refunded.');

    app()->call([new ReconcilePayments, 'handle']);
    post_webhook(...fake_gateway()->webhook(pa_provider($payment), 'payment.paid', 'evt_again'))->assertOk();
    expect(DB::table('refunds')->count())->toBe(1)->and(pa_status($appointment))->toBe($status);
    $data = pa_get("/api/v1/appointments/{$appointment}", session_for($this->patient))->json('data');
    expect($data['paid_online']['amount'])->toBe(0)->and($data['due_at_clinic']['amount'])->toBe(0)
        ->and($data['expiry_reason'] ?? null)->toBe($end === 'not answered' ? 'CLINIC_DID_NOT_ANSWER' : null);
    $read = pa_get("/api/v1/payments/{$payment}", session_for($this->patient))->json('data');
    expect($read['expiry_reason'] ?? null)->toBe($end === 'not answered' ? 'CLINIC_DID_NOT_ANSWER' : null)
        ->and($read['appointment_status'])->toBe($status)->and($read['due_at_clinic']['amount'])->toBe(0)
        ->and($read['refund']['reason_code'])->toBe('BOOKING_NOT_APPROVED');
})->with([
    ['declined', 'CANCELLED'], ['not answered', 'EXPIRED'], ['the patient cancels', 'CANCELLED'], ['the clinic cancels', 'CANCELLED'], ['staff record the patient asking', 'CANCELLED'],
])->with([['RESERVATION_FEE', 20000], ['FULL_ONLINE', 65000]]);

it('previews the full refund of a waiting booking', function () {
    pa_at('2027-03-07 18:00');
    ['appointment' => $appointment] = pa_waiting(3);

    expect(pa_get("/api/v1/appointments/{$appointment}")->json('data.cancellation_preview'))->toBe([
        'refund_eligibility' => 'FULL', 'refund_request_amount' => ['amount' => 20000, 'currency' => 'PHP'], 'free_cancel_until' => '2027-03-08T01:15:00Z', 'refund_by_itself' => true,
    ]);
});

it('waits for the clinic after a late payment whose time is still free', function () {
    $appointment = pa_book();
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    $this->travel(31)->minutes();
    app(SlotHolds::class)->expireDue();
    expect(pa_status($appointment))->toBe('EXPIRED');

    pa_capture($payment);

    expect(pa_status($appointment))->toBe('PENDING_CONFIRMATION')->and(pa_local($appointment))->toBe('2027-03-04 10:31')
        ->and(pa_refunds())->toBe([])
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        ->and(DB::table('appointment_status_history')->orderBy('id')->pluck('to_status')->all())->toBe(['PENDING_PAYMENT', 'EXPIRED', 'PENDING_CONFIRMATION']);
});

it('returns the money and ends the booking when the payment arrives too late for the clinic\'s open hour', function (string $booked, string $paid, bool $swept) {
    pa_at($booked);
    $appointment = pa_book(3); // 10:15 on Monday: the last moment the clinic can still be given its open hour is 08:15
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    pa_at($paid);
    if ($swept) {
        app(SlotHolds::class)->expireDue();
    }

    pa_capture($payment);

    expect(pa_status($appointment))->toBe('EXPIRED')->and(pa_local($appointment))->toBeNull()
        ->and(pa_refunds())->toBe([['reason_code' => 'LATE_PAYMENT_SLOT_LOST', 'status' => 'SUCCEEDED', 'amount' => 20000]])
        ->and(pa_net())->toBe([])
        ->and(DB::table('appointment_status_history')->whereIn('to_status', ['PENDING_CONFIRMATION', 'CONFIRMED'])->count())->toBe(0)
        ->and(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(0)
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[3])->value('status'))->toBe('OPEN');
    // A booking that ended on the payment says so; one whose hold had already ended just expired (review book9 N-5).
    $reason = $swept ? null : 'PAYMENT_TOO_LATE_FOR_CLINIC';
    $mine = session_for($this->patient);
    expect(pa_get("/api/v1/appointments/{$appointment}", $mine)->json('data.expiry_reason'))->toBe($reason)
        ->and(pa_get('/api/v1/appointments', $mine)->json('data.0.expiry_reason'))->toBe($reason)
        ->and(pa_get("/api/v1/appointments/{$appointment}", $this->manager)->json('data.expiry_reason'))->toBe($reason)
        ->and(pa_get("/api/v1/payments/{$payment}", $mine)->json('data.expiry_reason'))->toBe($reason);
})->with([
    'while the time is still held' => ['2027-03-08 08:05', '2027-03-08 08:20', false],
    'after the hold ended' => ['2027-03-07 18:00', '2027-03-08 08:20', true],
    'after the hold ended, not yet swept' => ['2027-03-07 18:00', '2027-03-08 08:20', false],
]);

it('does not start a payment the clinic could no longer be given its open hour for', function () {
    pa_at('2027-03-08 08:12');
    $appointment = pa_book(3);
    pa_at('2027-03-08 08:17');

    pa_start($appointment)->assertStatus(409)->assertJsonPath('reason_code', 'approval_time_passed');
    pa_get("/api/v1/appointments/{$appointment}", session_for($this->patient))->assertOk()->assertJsonPath('data.pay_blocked_reason', 'approval_time_passed');

    expect(DB::table('payments')->count())->toBe(0);
});

it('says a payment is under review, not that the time is too close (review book13b B-2)', function () {
    pa_at('2027-03-08 08:12');
    $appointment = pa_book(3);
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    pa_capture($payment, amount: 100);
    pa_at('2027-03-08 08:17');

    pa_get("/api/v1/appointments/{$appointment}", session_for($this->patient))->assertOk()->assertJsonPath('data.pay_blocked_reason', 'payment_under_review');
    pa_start($appointment)->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
});

it('hands out no payment link once the clinic can no longer be given its open hour (review book9 B-5)', function () {
    pa_at('2027-03-08 08:05');
    $appointment = pa_book(3); // 10:15
    $payment = pa_start($appointment)->assertCreated()->json('data.id');
    pa_at('2027-03-08 08:13');
    $mine = session_for($this->patient);
    expect(pa_get("/api/v1/payments/{$payment}", $mine)->assertOk()->json('data.next_action'))->not->toBeNull();
    pa_at('2027-03-08 08:17');

    pa_get("/api/v1/payments/{$payment}", $mine)->assertOk()->assertJsonPath('data.next_action', null);
    pa_get("/api/v1/appointments/{$appointment}/payment", $mine)->assertOk()->assertJsonPath('data.next_action', null);

    // Money that still arrives is returned in full.
    pa_capture($payment);
    expect(pa_status($appointment))->toBe('EXPIRED')->and(array_map(fn (array $r) => [$r['status'], $r['amount']], pa_refunds()))->toBe([['SUCCEEDED', 20000]]);
});

it('does not tell a patient to choose a later time when the clinic would refuse every one of them (review book9 N-4)', function () {
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'AUTO']);
    pa_at('2027-03-08 08:05');
    $soon = $this->slots;
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')->orderBy('starts_at')->pluck('id')->all();
    $appointment = pa_book(5);
    pa_capture(pa_start($appointment)->assertCreated()->json('data.id'));
    $this->slots = $soon;
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'MANUAL']);
    pa_at('2027-03-08 08:30'); // too close to 10:15 for the clinic's open hour
    $this->headers = session_for($this->patient);

    pa_act($this->headers, $appointment, 'reschedule', ['reservation_id' => pa_hold(3)])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');
});

it('never brings back an unanswered booking with a second payment: it goes to Finance', function () {
    $appointment = pa_book();
    $first = pa_start($appointment)->assertCreated()->json('data.id');
    fake_gateway()->settle(pa_provider($first), PaymentStatus::Failed);
    post_webhook(...fake_gateway()->webhook(pa_provider($first), 'payment.failed', 'evt_failed'))->assertOk();
    $second = pa_start($appointment, 'MAYA')->assertCreated()->json('data.id');
    pa_capture($second);
    pa_at('2027-03-05 10:00');
    app()->call([new ExpireUnansweredBookings, 'handle']);

    pa_capture($first);

    expect(pa_status($appointment))->toBe('EXPIRED')
        ->and(pa_refunds())->toBe([['reason_code' => 'BOOKING_NOT_APPROVED', 'status' => 'SUCCEEDED', 'amount' => 20000], ['reason_code' => 'SERVICE_ISSUE', 'status' => 'REQUESTED', 'amount' => 20000]]);
});

it('keeps the money for Finance to return when a second charge arrives while the clinic is asked', function () {
    $appointment = pa_book();
    $first = pa_start($appointment)->assertCreated()->json('data.id');
    fake_gateway()->settle(pa_provider($first), PaymentStatus::Failed);
    post_webhook(...fake_gateway()->webhook(pa_provider($first), 'payment.failed', 'evt_failed'))->assertOk();
    $second = pa_start($appointment, 'MAYA')->assertCreated()->json('data.id');
    pa_capture($second);

    pa_capture($first);
    pa_act($this->manager, $appointment, 'decline')->assertOk();

    expect(pa_refunds())->toBe([['reason_code' => 'SERVICE_ISSUE', 'status' => 'REQUESTED', 'amount' => 20000], ['reason_code' => 'BOOKING_NOT_APPROVED', 'status' => 'SUCCEEDED', 'amount' => 20000]]);
});

it('moves no paid or waived visit onto a time the clinic would now have to approve', function (bool $waived) {
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'AUTO']);
    $appointment = pa_book();
    if ($waived) {
        pa_act($this->manager, $appointment, 'fee-waiver', ['reason_code' => 'GOODWILL'])->assertOk();
    } else {
        pa_capture(pa_start($appointment)->assertCreated()->json('data.id'));
    }
    expect(pa_status($appointment))->toBe('CONFIRMED')->and(pa_local($appointment))->toBeNull();
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'MANUAL']);

    pa_act($this->headers, $appointment, 'reschedule', ['reservation_id' => pa_hold(4)])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_terms_changed');

    expect(DB::table('appointments')->value('reschedule_count'))->toBe(0);
})->with([true, false]);

it('takes a manager\'s waiver at a clinic that approves by hand as its approval: the patient may not move the time', function () {
    $appointment = pa_book();

    pa_act($this->manager, $appointment, 'fee-waiver', ['reason_code' => 'GOODWILL'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

    expect(pa_get("/api/v1/appointments/{$appointment}")->json('data.allowed_actions'))->not->toContain('reschedule');
    pa_act($this->headers, $appointment, 'reschedule', ['reservation_id' => pa_hold(4)])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_needs_approval');
});

it('confirms on payment as today while the switch is off', function () {
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    $hold = pa_hold(0);
    app('auth')->forgetGuards();
    $appointment = $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $payment = pa_start($appointment)->assertCreated()->json('data.id');

    pa_capture($payment);

    expect(pa_status($appointment))->toBe('CONFIRMED')->and(pa_local($appointment))->toBeNull()->and(DB::table('appointment_terms')->count())->toBe(0);
});

it('goes on with the other unanswered bookings when one of them cannot be ended, and reports it (review book9 B-3)', function () {
    Exceptions::fake();
    $first = pa_waiting();
    $this->travel(1)->minutes();
    $second = pa_waiting(1);
    // The first one's refund cannot be written, run after run.
    $real = app(CancellationRefunds::class);
    $failing = Mockery::mock(CancellationRefunds::class);
    $failing->shouldReceive('returnUnapproved')->andReturnUsing(fn (string $id) => $id === $first['appointment']
        ? throw new RuntimeException('forced') : $real->returnUnapproved($id));
    $failing->shouldReceive('closeOpenPayments')->andReturnUsing(fn (string $id) => $real->closeOpenPayments($id));
    app()->instance(CancellationRefunds::class, $failing);
    pa_at('2027-03-08 09:15');

    app()->call([new ExpireUnansweredBookings, 'handle']);

    expect(pa_status($first['appointment']))->toBe('PENDING_CONFIRMATION')
        ->and(pa_status($second['appointment']))->toBe('EXPIRED')
        ->and(array_column(pa_refunds(), 'reason_code'))->toBe(['BOOKING_NOT_APPROVED']);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'forced');
});

it('says on every appointment read how the accepted terms have it approved (web18b)', function (string $mode) {
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => $mode]);
    $appointment = pa_book();

    foreach ([$this->headers, $this->manager] as $headers) {
        expect(pa_get("/api/v1/appointments/{$appointment}", $headers)->assertOk()->json('data.approval_mode'))->toBe($mode);
    }
    expect(pa_get('/api/v1/appointments')->assertOk()->json('data.0.approval_mode'))->toBe($mode);

    pa_act($this->headers, $appointment, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.approval_mode', $mode);
})->with(['MANUAL', 'AUTO']);

it('cancels nothing when the clinic approved after the patient was told the money returns by itself (web18b)', function () {
    ['appointment' => $appointment] = pa_waiting();
    $shown = pa_get("/api/v1/appointments/{$appointment}")->assertOk()->json('data.cancellation_preview');
    expect($shown['refund_by_itself'])->toBeTrue();
    $cancel = ['reason' => 'OTHER', 'expected_refund_eligibility' => $shown['refund_eligibility'], 'expected_refund_by_itself' => true];
    pa_act($this->manager, $appointment, 'approve')->assertOk();

    pa_act($this->headers, $appointment, 'cancel', $cancel)->assertStatus(409)->assertJsonPath('reason_code', 'refund_changed');

    expect(pa_status($appointment))->toBe('CONFIRMED')->and(pa_refunds())->toBe([])
        ->and(pa_get("/api/v1/appointments/{$appointment}")->json('data.cancellation_preview'))->not->toHaveKey('refund_by_itself');
    // Shown the approved booking's outcome, the patient cancels, and staff decide the request.
    pa_act($this->headers, $appointment, 'cancel', [...$cancel, 'expected_refund_by_itself' => false])->assertOk();
    expect(array_column(pa_refunds(), 'status'))->toBe(['REQUESTED']);
});

it('cancels a waiting booking that the patient was told returns the money, and takes a client that says nothing (web18b)', function (array $expected) {
    ['appointment' => $appointment] = pa_waiting();

    pa_act($this->headers, $appointment, 'cancel', ['reason' => 'OTHER', ...$expected])->assertOk();

    expect(pa_refunds())->toBe([['reason_code' => 'BOOKING_NOT_APPROVED', 'status' => 'SUCCEEDED', 'amount' => 20000]]);
})->with([[['expected_refund_by_itself' => true, 'expected_refund_eligibility' => 'FULL']], [[]]]);
