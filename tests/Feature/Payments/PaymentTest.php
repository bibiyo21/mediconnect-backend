<?php

use App\Modules\Patients\Models\Dependent;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;
use App\Modules\Payments\Gateways\DisabledPaymentGateway;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use App\Modules\Payments\Jobs\ProcessPaymentWebhook;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Jobs\ReconcilePayments;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Increment 6.2: paying a PENDING_PAYMENT appointment through the fake gateway. The server sets the amount; only the gateway's own
 * answer marks anything paid; a late payment confirms the same time or is returned in full (D-10), and
 * money captured for a cancelled booking is returned in full (D-10a).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $this->doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $manager, $this->doctorHeaders);
    $this->managerHeaders = $manager;
    $service = $this->postJson('/api/v1/doctors/me/services', in_person($this->locationId, 65000), $this->doctorHeaders)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->pluck('id')->all();
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
});

/** @return array{appointment: string, hold: string} a PENDING_PAYMENT booking of this patient */
function pay_booking(array $headers, string $slotId): array
{
    app('auth')->forgetGuards();
    $hold = test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
    app('auth')->forgetGuards();
    $id = test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');

    return ['appointment' => $id, 'hold' => $hold];
}

function pay(array $headers, string $appointmentId, array $extra = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $appointmentId, 'method' => 'GCASH', ...$extra],
        [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function pay_read(array $headers, string $path): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/'.$path, $headers);
}

function provider_id(string $paymentId): string
{
    return (string) DB::table('payments')->where('id', $paymentId)->value('provider_payment_id');
}

/** The payer approves at the gateway and the gateway calls us. */
function gateway_says(string $paymentId, PaymentStatus $status, string $eventId = 'evt_1'): TestResponse
{
    fake_gateway()->settle(provider_id($paymentId), $status);

    return post_webhook(...fake_gateway()->webhook(provider_id($paymentId), 'payment.'.strtolower($status->value), $eventId));
}

/** @return list<string> "TYPE account direction amount" of every posting */
function ledger_lines(): array
{
    return DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')->orderBy('l.id')->get(['t.transaction_type', 'l.account_type', 'l.direction', 'l.amount'])
        ->map(fn ($r) => "{$r->transaction_type} {$r->account_type} {$r->direction} {$r->amount}")->all();
}

/** The one automatic refund of a payment: full captured amount, confirmed by the gateway, balanced, system only. */
function returned_in_full(string $paymentId, string $reason): void
{
    expect(DB::table('refunds')->get(['reason_code', 'status', 'amount', 'requested_by', 'approved_by'])->all())
        ->toEqual([(object) ['reason_code' => $reason, 'status' => 'SUCCEEDED', 'amount' => 65000, 'requested_by' => null, 'approved_by' => null]])
        ->and(DB::table('payments')->where('id', $paymentId)->first(['status', 'refunded_amount']))->toEqual((object) ['status' => 'REFUNDED', 'refunded_amount' => 65000])
        ->and(fake_gateway()->refundsOf(provider_id($paymentId)))->toBe([65000])
        ->and(ledger_lines())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE REFUND_PAYABLE C 65000', 'REFUND REFUND_PAYABLE D 65000', 'REFUND GATEWAY_CLEARING C 65000'])
        ->and(DB::table('audit_logs')->where('action', 'like', 'refunds.%')->whereNotNull('actor_user_id')->count())->toBe(0)
        ->and(DB::table('notifications')->whereIn('type', ['payments.refund_started', 'payments.refunded'])->count())->toBe(2);
}

function lose_hold(): void
{
    test()->travel(21)->minutes();
    app(SlotHolds::class)->expireDue();
}

it('starts a payment at the booked fee, ignores client money and card fields, extends the hold once and replays the key', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $held = CarbonImmutable::parse((string) DB::table('appointment_slot_reservations')->where('id', $booking['hold'])->value('expires_at'));
    $key = (string) Str::uuid7();
    $junk = ['amount' => 1, 'currency' => 'USD', 'status' => 'PAID', 'card_number' => '4111111111111111', 'cvv' => '123'];

    $data = pay($this->headers, $booking['appointment'], $junk, $key)->assertCreated()->json('data');

    expect($data['amount'])->toBe(['amount' => 65000, 'currency' => 'PHP'])
        ->and($data['status'])->toBe('PENDING')
        ->and($data['appointment_status'])->toBe('PENDING_PAYMENT')
        ->and($data['next_action']['type'])->toBe('REDIRECT')
        ->and($data['refund'])->toBeNull()
        ->and(CarbonImmutable::parse($data['expires_at'])->getTimestamp())->toBe($held->addMinutes(10)->getTimestamp())
        ->and(DB::table('appointment_slot_reservations')->where('id', $booking['hold'])->value('extended_count'))->toBe(1)
        ->and(json_encode(DB::table('payments')->get()))->not->toContain('4111111111111111')
        ->and(DB::table('payment_attempts')->count())->toBe(1);

    pay($this->headers, $booking['appointment'], $junk, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $data['id']);
    // A new key (the app restarted) gets the same open payment, with no second extension.
    pay($this->headers, $booking['appointment'])->assertCreated()->assertJsonPath('data.id', $data['id'])->assertJsonPath('data.expires_at', $data['expires_at']);
    pay($this->headers, $booking['appointment'], ['method' => 'MAYA'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_in_progress');
    expect(DB::table('payments')->count())->toBe(1)->and(DB::table('financial_ledger')->count())->toBe(0);
});

it('refuses payment without a key, after the hold ended, or when nothing is due', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $booking['appointment'], 'method' => 'GCASH'], $this->headers)->assertStatus(400);
    pay($this->headers, $booking['appointment'], ['method' => 'BITCOIN'])->assertStatus(422);

    $this->travel(11)->minutes();
    pay($this->headers, $booking['appointment'])->assertStatus(409)->assertJsonPath('reason_code', 'hold_expired');
    app(SlotHolds::class)->expireDue();
    pay($this->headers, $booking['appointment'])->assertStatus(409)->assertJsonPath('reason_code', 'not_awaiting_payment');
    expect(DB::table('payments')->count())->toBe(0);
});

it('lets only the patient pay and read the payment', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    $stranger = session_for(patient_account());

    pay($stranger, $booking['appointment'])->assertNotFound();
    pay_read($stranger, "payments/{$id}")->assertNotFound();
    pay_read($stranger, "appointments/{$booking['appointment']}/payment")->assertNotFound();
    // The doctor sees the appointment but is not its payer.
    pay($this->doctorHeaders, $booking['appointment'])->assertForbidden();
    pay_read($this->doctorHeaders, "payments/{$id}")->assertNotFound();
    pay_read($this->doctorHeaders, "appointments/{$booking['appointment']}/payment")->assertForbidden();
    // Finance and SUPER_ADMIN have no standing on these routes (payment administration comes later).
    foreach ([Role::FinanceOfficer, Role::SuperAdmin] as $role) {
        app('auth')->forgetGuards();
        pay_read(session_for(account($role)), "payments/{$id}")->assertNotFound();
    }
    app('auth')->forgetGuards();
    $this->getJson("/api/v1/payments/{$id}")->assertUnauthorized();
    $this->postJson('/api/v1/payments', [])->assertUnauthorized();

    pay_read($this->headers, "payments/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    pay_read($this->headers, "appointments/{$booking['appointment']}/payment")->assertOk()->assertJsonPath('data.id', $id);
});

it('confirms the appointment from a signed webhook once, with a balanced ledger and a system audit trail', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');

    gateway_says($id, PaymentStatus::Paid)->assertOk();
    // The same event again, and another event for the same payment (scenario 5).
    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1'))->assertOk();
    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_2'))->assertOk();

    expect(DB::table('payments')->where('id', $id)->first(['status', 'confirmed_via']))->toEqual((object) ['status' => 'PAID', 'confirmed_via' => 'WEBHOOK'])
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('appointment_slot_reservations')->value('status'))->toBe('CONVERTED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        ->and(DB::table('payment_webhooks')->pluck('processing_status')->all())->toBe(['PROCESSED', 'PROCESSED'])
        ->and(ledger_lines())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE DOCTOR_PAYABLE C 65000'])
        ->and(DB::table('appointment_status_history')->orderBy('id')->pluck('actor_type')->all())->toBe(['PATIENT', 'SYSTEM'])
        ->and(DB::table('audit_logs')->whereIn('action', ['payments.captured', 'appointments.status_changed'])->whereNotNull('actor_user_id')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'payments.captured')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'appointments.confirmed')->count())->toBe(2)
        ->and(DB::table('refunds')->count())->toBe(0);
    pay($this->headers, $booking['appointment'])->assertStatus(409)->assertJsonPath('reason_code', 'not_awaiting_payment');
});

it('rejects a bad, missing or old signature without letting it block the genuine event', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($id), PaymentStatus::Paid);
    [$body, $signature] = fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1');
    $other = new FakePaymentGateway('another-secret', 300);

    post_webhook($body, null)->assertUnauthorized();
    post_webhook($body, $other->webhook(provider_id($id), 'payment.paid', 'evt_1')[1])->assertUnauthorized();
    post_webhook(str_replace('payment.paid', 'payment.paiD', $body), $signature)->assertUnauthorized();
    $this->travel(6)->minutes();
    post_webhook($body, $signature)->assertUnauthorized();
    post_webhook($body, $signature, 'paymongo')->assertNotFound();

    expect(DB::table('payments')->value('status'))->toBe('PENDING')
        ->and(DB::table('payment_webhooks')->where('signature_valid', false)->count())->toBe(4)
        ->and(json_encode(DB::table('payment_webhooks')->pluck('payload')))->not->toContain('evt_1')
        ->and(DB::table('security_events')->where('event_type', 'PAYMENT_WEBHOOK_REJECTED')->count())->toBe(4);

    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1'))->assertOk();
    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
});

it('takes nothing from a webhook or a client: only the gateway answer counts, at the right amount', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');

    // The event claims success but the gateway still says pending.
    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1'))->assertOk();
    $this->travel(11)->seconds();
    pay_read($this->headers, "payments/{$id}")->assertOk()->assertJsonPath('data.status', 'PENDING');

    fake_gateway()->settle(provider_id($id), PaymentStatus::Paid, 100);
    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_2'))->assertOk();

    expect(DB::table('payments')->first(['status', 'failure_code']))->toEqual((object) ['status' => 'PENDING', 'failure_code' => 'AMOUNT_MISMATCH'])
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('financial_ledger')->count())->toBe(0);
});

it('confirms on the status poll when the webhook never arrives (success after a client timeout)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($id), PaymentStatus::Paid);
    $this->travel(11)->seconds();

    pay_read($this->headers, "appointments/{$booking['appointment']}/payment")->assertOk()->assertJsonPath('data.status', 'PAID')
        ->assertJsonPath('data.appointment_status', 'CONFIRMED')->assertJsonPath('data.next_action', null);

    expect(DB::table('payments')->value('confirmed_via'))->toBe('SERVER_VERIFY')
        // Found inside the patient's own request, still recorded as the system's doing.
        ->and(DB::table('audit_logs')->where('action', 'payments.captured')->value('actor_user_id'))->toBeNull();
});

it('keeps the booking payable after a failed payment', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');

    gateway_says($id, PaymentStatus::Failed)->assertOk();

    expect(DB::table('payments')->value('status'))->toBe('FAILED')
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('notifications')->where('type', 'payments.failed')->count())->toBe(1);
    $second = pay($this->headers, $booking['appointment'], ['method' => 'MAYA'])->assertCreated()->json('data.id');
    expect($second)->not->toBe($id)->and(DB::table('appointment_slot_reservations')->value('extended_count'))->toBe(1);
});

it('confirms a late payment when the same time is still free', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    lose_hold();
    expect(DB::table('appointments')->value('status'))->toBe('EXPIRED');

    gateway_says($id, PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        ->and(DB::table('appointment_status_history')->orderBy('id')->pluck('to_status')->all())->toBe(['PENDING_PAYMENT', 'EXPIRED', 'CONFIRMED'])
        ->and(DB::table('refunds')->count())->toBe(0);
});

it('returns a late payment in full when the time is gone', function (string $how) {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    lose_hold();
    $other = session_for(patient_account()); // signed in after the clock moved
    $this->headers = session_for($this->patient);
    if ($how === 'held by someone else') {
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->slots[0]], [...$other, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated();
    } else {
        pay_booking($other, $this->slots[0]);
    }

    gateway_says($id, PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->where('id', $booking['appointment'])->value('status'))->toBe('EXPIRED');
    returned_in_full($id, 'LATE_PAYMENT_SLOT_LOST');
    pay_read($this->headers, "payments/{$id}")->assertOk()->assertJsonPath('data.refund.reason_code', 'LATE_PAYMENT_SLOT_LOST')->assertJsonPath('data.refund.status', 'SUCCEEDED');
})->with(['held by someone else', 'booked by someone else']);

/* D-10a (owner, 2026-12-08): money captured for a booking that is already cancelled goes back by itself. */

/** @return array{appointment: string, payment: string} a booking cancelled while its payment is still open */
function cancelled_with_open_payment(array $headers, string $slotId, ?array $canceller = null, string $reason = 'OTHER'): array
{
    $booking = pay_booking($headers, $slotId);
    $payment = pay($headers, $booking['appointment'])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    test()->postJson("/api/v1/appointments/{$booking['appointment']}/cancel", ['reason' => $reason], [...($canceller ?? $headers), 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    return ['appointment' => $booking['appointment'], 'payment' => $payment];
}

it('refunds the captured amount of a payment that lands on a cancelled booking, as the system, with a full audit trail', function (string $by) {
    $case = $by === 'patient' ? cancelled_with_open_payment($this->headers, $this->slots[0])
        : cancelled_with_open_payment($this->headers, $this->slots[0], $this->doctorHeaders, 'DOCTOR_UNAVAILABLE');

    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CANCELLED');
    returned_in_full($case['payment'], 'CAPTURE_ON_CANCELLED_BOOKING');
    $audit = DB::table('audit_logs')->whereIn('action', ['payments.captured', 'refunds.created', 'refunds.processing', 'refunds.succeeded']);
    expect((clone $audit)->orderBy('id')->pluck('action')->all())->toBe(['payments.captured', 'refunds.created', 'refunds.processing', 'refunds.succeeded'])
        ->and((clone $audit)->whereNotNull('actor_user_id')->count())->toBe(0);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.refund.reason_code', 'CAPTURE_ON_CANCELLED_BOOKING')
        ->assertJsonPath('data.refund.status', 'SUCCEEDED')->assertJsonPath('data.appointment_status', 'CANCELLED');
})->with(['patient', 'doctor']);

it('refunds nothing on a cancelled booking unless the gateway reports the money captured', function (PaymentStatus $status) {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);

    // The event claims success; the gateway's own answer does not.
    fake_gateway()->settle(provider_id($case['payment']), $status);
    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_1'))->assertOk();

    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('financial_ledger')->count())->toBe(0)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
})->with([PaymentStatus::Pending, PaymentStatus::Authorized, PaymentStatus::Failed]);

it('opens and sends one refund however often the capture is delivered, polled, reconciled or re-run', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);

    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();
    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_1'))->assertOk();
    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_2'))->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    app()->call([new ProcessRefund($refund), 'handle']);
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    returned_in_full($case['payment'], 'CAPTURE_ON_CANCELLED_BOOKING');
    // PostgreSQL allows no second automatic refund of one payment, under either system reason.
    expect(fn () => DB::transaction(fn () => DB::table('refunds')->insert(['id' => (string) Str::uuid7(), 'payment_id' => $case['payment'], 'amount' => 65000, 'currency' => 'PHP', 'reason_code' => 'LATE_PAYMENT_SLOT_LOST', 'status' => 'APPROVED'])))
        ->toThrow(QueryException::class);
});

it('keeps an unconfirmed refund pending, and says succeeded only when the gateway does', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'PENDING');

    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    $pending = function () use ($case) {
        expect(DB::table('refunds')->value('status'))->toBe('PROCESSING')
            ->and(DB::table('payments')->first(['status', 'refunded_amount']))->toEqual((object) ['status' => 'PAID', 'refunded_amount' => 0])
            ->and(ledger_lines())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE REFUND_PAYABLE C 65000'])
            ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe(0);
        pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.refund.status', 'PROCESSING')->assertJsonPath('data.status', 'PAID');
    };
    $pending();
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);
    $pending();
    expect(DB::table('audit_logs')->where('action', 'refunds.pending')->count())->toBe(1);

    fake_gateway()->settleRefunds(provider_id($case['payment']), 'SUCCEEDED');
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    returned_in_full($case['payment'], 'CAPTURE_ON_CANCELLED_BOOKING');
});

it('keeps a refused refund FAILED, listed for reconciliation, logged, and never retried', function () {
    Log::spy();
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');

    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    expect(DB::table('refunds')->first(['status', 'amount']))->toEqual((object) ['status' => 'FAILED', 'amount' => 65000])
        ->and(DB::table('refunds')->whereNotNull('needs_review_at')->count())->toBe(1)
        ->and(DB::table('payments')->value('status'))->toBe('PAID')
        ->and(DB::table('financial_ledger')->where('account_type', 'REFUND_PAYABLE')->pluck('direction')->all())->toBe(['C'])
        ->and(DB::table('audit_logs')->where('action', 'refunds.failed')->whereNull('actor_user_id')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe(0);
    Log::shouldHaveReceived('critical')->withArgs(fn ($m, $c) => ($c['metric'] ?? null) === 'PAYMENT_FAILURES' && isset($c['refund_id']))->once();
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.refund.status', 'FAILED');

    Queue::fake([ProcessRefund::class]);
    $this->travel(1)->days();
    app()->call([new ReconcilePayments, 'handle']);
    Queue::assertNotPushed(ProcessRefund::class);
});

it('stops retrying a refund the gateway never confirms and flags it for a person', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'PENDING');
    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    $this->travel(73)->hours();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('refunds')->value('status'))->toBe('PROCESSING')
        ->and(DB::table('refunds')->whereNotNull('needs_review_at')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->count())->toBe(1);
    Queue::fake([ProcessRefund::class]);
    $this->travel(1)->days();
    app()->call([new ReconcilePayments, 'handle']);
    Queue::assertNotPushed(ProcessRefund::class);
});

it('leaves a wrong captured amount to a person, even on a cancelled booking', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 100);

    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_1'))->assertOk();
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('payments')->first(['status', 'failure_code']))->toEqual((object) ['status' => 'PENDING', 'failure_code' => 'AMOUNT_MISMATCH'])
        ->and(DB::table('refunds')->count())->toBe(0)->and(DB::table('financial_ledger')->count())->toBe(0)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
});

it('stores only identifiers from a webhook, and ignores one for a payment it does not know', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    $billing = ['billing' => ['name' => 'Juan Dela Cruz', 'email' => 'juan@example.test', 'card_last4' => '4242']];

    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1', $billing))->assertOk();
    post_webhook(...fake_gateway()->webhook('fake_pay_unknown', 'payment.paid', 'evt_2'))->assertOk();

    expect(json_decode((string) DB::table('payment_webhooks')->where('provider_event_id', 'evt_1')->value('payload'), true))
        ->toEqualCanonicalizing(['id' => 'evt_1', 'type' => 'payment.paid', 'payment_id' => provider_id($id), 'reference' => null])
        ->and(json_encode(DB::table('payment_webhooks')->get()))->not->toContain('Juan')->not->toContain('4242')
        ->and(DB::table('payment_webhooks')->where('provider_event_id', 'evt_2')->value('processing_status'))->toBe('IGNORED');
});

it('never answers "released" for a hold that a booking was made from', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $release = function () use ($booking) {
        app('auth')->forgetGuards();

        return $this->deleteJson("/api/v1/availability/holds/{$booking['hold']}", [], $this->headers);
    };

    $release()->assertStatus(422);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($id, PaymentStatus::Paid)->assertOk();
    expect(DB::table('appointment_slot_reservations')->value('status'))->toBe('CONVERTED');
    $release()->assertStatus(422);
    expect(DB::table('appointment_slot_reservations')->value('status'))->toBe('CONVERTED');
});

it('holds a second payment of a paid booking for finance approval instead of refunding it by itself', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $first = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($first, PaymentStatus::Failed);
    $second = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($second, PaymentStatus::Paid, 'evt_2');

    // The "failed" first one turns out to have been charged after all.
    gateway_says($first, PaymentStatus::Paid, 'evt_3')->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('refunds')->first(['payment_id', 'reason_code', 'status']))->toEqual((object) ['payment_id' => $first, 'reason_code' => 'SERVICE_ISSUE', 'status' => 'REQUESTED'])
        ->and(fake_gateway()->refundsOf(provider_id($first)))->toBe([]);
    // The poll shows the payment that bought the visit, not the one waiting to be returned.
    pay_read($this->headers, "appointments/{$booking['appointment']}/payment")->assertOk()->assertJsonPath('data.id', $second);

    // Neither reconciliation nor a refund job sends it.
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);
    app()->call([new ProcessRefund((string) DB::table('refunds')->value('id')), 'handle']);
    expect(DB::table('refunds')->value('status'))->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($first)))->toBe([]);
});

it('reconciles a payment, a webhook and a refund whose jobs were lost', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($id), PaymentStatus::Paid);
    Queue::fake([ProcessPaymentWebhook::class]);
    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1'))->assertOk();
    Queue::assertPushedOn('payments', ProcessPaymentWebhook::class);
    expect(DB::table('payments')->value('status'))->toBe('PENDING');

    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('payments')->first(['status', 'confirmed_via']))->toEqual((object) ['status' => 'PAID', 'confirmed_via' => 'RECONCILIATION'])
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
    Queue::assertPushed(ProcessPaymentWebhook::class, 2);

    // An approved system refund left behind is sent, and sending it again moves no more money.
    DB::table('refunds')->insert(['id' => $refund = (string) Str::uuid7(), 'payment_id' => $id, 'amount' => 65000, 'currency' => 'PHP', 'reason_code' => 'LATE_PAYMENT_SLOT_LOST', 'status' => 'PROCESSING', 'created_at' => now(), 'updated_at' => now()->subMinutes(5)]);
    app()->call([new ReconcilePayments, 'handle']);
    app()->call([new ReconcilePayments, 'handle']);
    expect(DB::table('refunds')->where('id', $refund)->value('status'))->toBe('SUCCEEDED')
        ->and(fake_gateway()->refundsOf(provider_id($id)))->toBe([65000]);
});

it('expires an open payment the gateway has forgotten, a day after its expiry', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    Cache::forget('fake-gateway:'.provider_id($id));
    $reconcile = function () {
        app()->call([new ReconcilePayments, 'handle']);

        return DB::table('payments')->value('status');
    };

    $this->travel(2)->hours();
    expect($reconcile())->toBe('PENDING');
    $this->travel(1)->days();
    expect($reconcile())->toBe('EXPIRED');
});

it('survives a gateway that does not answer: 503, then one payment on retry', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $real = fake_gateway();
    app()->instance(PaymentGatewayInterface::class, new class($real) implements PaymentGatewayInterface
    {
        public bool $down = true;

        public function __construct(private FakePaymentGateway $real) {}

        public function key(): string
        {
            return 'fake';
        }

        public function assertAvailable(): void {}

        public function createPayment(PaymentOrder $order): GatewayCheckout
        {
            $checkout = $this->real->createPayment($order); // the gateway got it, the answer was lost

            return $this->down ? throw new PaymentsUnavailable : $checkout;
        }

        public function verifyPayment(string $providerPaymentId): ?GatewayPayment
        {
            return $this->real->verifyPayment($providerPaymentId);
        }

        public function getPaymentStatus(string $reference): ?GatewayPayment
        {
            return $this->real->getPaymentStatus($reference);
        }

        public function handleWebhook(string $rawBody, array $headers): GatewayEvent
        {
            return $this->real->handleWebhook($rawBody, $headers);
        }

        public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund
        {
            return $this->real->refundPayment($providerPaymentId, $refundReference, $amount, $currency);
        }

        public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund
        {
            return $this->real->refundStatus($providerPaymentId, $refundReference);
        }
    });
    $key = (string) Str::uuid7();

    pay($this->headers, $booking['appointment'], [], $key)->assertStatus(503)->assertJsonPath('code', 'DEPENDENCY_UNAVAILABLE');
    expect(DB::table('payments')->first(['status', 'provider_payment_id']))->toEqual((object) ['status' => 'INITIATED', 'provider_payment_id' => null]);
    app(PaymentGatewayInterface::class)->down = false;
    pay($this->headers, $booking['appointment'], [], $key)->assertCreated()->assertJsonPath('data.status', 'PENDING');
    expect(DB::table('payments')->count())->toBe(1);
});

it('cannot take money outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');
    expect(app(PaymentGatewayInterface::class))->toBeInstanceOf(DisabledPaymentGateway::class)
        ->and(fn () => new FakePaymentGateway('s', 300))->toThrow(LogicException::class);
    app()->detectEnvironment(fn () => 'testing');

    $booking = pay_booking($this->headers, $this->slots[0]);
    config(['payments.driver' => 'none']);
    pay($this->headers, $booking['appointment'])->assertStatus(503);
    post_webhook('{}', null, 'none')->assertNotFound();
    expect(DB::table('payments')->count())->toBe(0)->and(DB::table('appointment_slot_reservations')->value('extended_count'))->toBe(0);
});

it('keeps money records append-only and balanced in PostgreSQL', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($id, PaymentStatus::Paid);
    $refused = fn (Closure $write) => expect(fn () => DB::transaction($write))->toThrow(QueryException::class);

    $refused(fn () => DB::table('financial_ledger')->update(['amount' => 1]));
    $refused(fn () => DB::table('financial_ledger')->delete());
    $refused(fn () => DB::table('payment_transactions')->update(['amount' => 1]));
    $refused(fn () => DB::table('payment_webhooks')->update(['payload' => '{}']));
    $refused(fn () => DB::table('payment_webhooks')->delete());
    // A second capture of the same payment.
    $refused(fn () => DB::table('payment_transactions')->insert(['id' => (string) Str::uuid7(), 'transaction_type' => 'PAYMENT_CAPTURE', 'payment_id' => $id, 'amount' => 65000, 'currency' => 'PHP', 'occurred_at' => now()]));
    // One-sided posting: the deferred check fires when constraints are made immediate (at commit in production).
    $refused(function () use ($id) {
        DB::table('payment_transactions')->insert(['id' => $tx = (string) Str::uuid7(), 'transaction_type' => 'ADJUSTMENT', 'payment_id' => $id, 'amount' => 5, 'currency' => 'PHP', 'occurred_at' => now()]);
        DB::table('financial_ledger')->insert(['payment_transaction_id' => $tx, 'account_type' => 'ADJUSTMENT', 'direction' => 'D', 'amount' => 5, 'currency' => 'PHP', 'entry_at' => now()]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
    // No lines, balanced lines for another amount, or in another currency.
    foreach ([[], [4, 'PHP'], [5, 'USD']] as $lines) {
        $refused(function () use ($id, $lines) {
            DB::statement('SET CONSTRAINTS ALL DEFERRED');
            DB::table('payment_transactions')->insert(['id' => $tx = (string) Str::uuid7(), 'transaction_type' => 'ADJUSTMENT', 'payment_id' => $id, 'amount' => 5, 'currency' => 'PHP', 'occurred_at' => now()]);
            foreach ($lines === [] ? [] : ['D', 'C'] as $direction) {
                DB::table('financial_ledger')->insert(['payment_transaction_id' => $tx, 'account_type' => 'ADJUSTMENT', 'direction' => $direction, 'amount' => $lines[0], 'currency' => $lines[1], 'entry_at' => now()]);
            }
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
    }
});

function pay_actions(array $headers, string $appointmentId): array
{
    return pay_read($headers, "appointments/{$appointmentId}")->assertOk()->json('data.allowed_actions');
}

it('offers pay only while a payment would be accepted', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    expect(pay_actions($this->headers, $id))->toContain('pay');

    $payment = pay($this->headers, $id)->assertCreated()->json('data.id');
    // The same method still returns the open payment.
    expect(pay_actions($this->headers, $id))->toContain('pay');

    gateway_says($payment, PaymentStatus::Paid)->assertSuccessful();
    expect(pay_actions($this->headers, $id))->not->toContain('pay');
    pay($this->headers, $id)->assertStatus(409)->assertJsonPath('reason_code', 'not_awaiting_payment');
});

it('does not offer pay once the hold has ended, before the sweep', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    $this->travel(21)->minutes();

    expect(pay_actions(session_for($this->patient), $id))->not->toContain('pay');
    pay(session_for($this->patient), $id)->assertStatus(409)->assertJsonPath('reason_code', 'hold_expired');
});

it('does not offer pay when no gateway can take payments', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    config(['payments.driver' => 'none']);

    expect(pay_actions($this->headers, $id))->not->toContain('pay')->toContain('cancel');
    pay($this->headers, $id)->assertStatus(503);
});

it('does not offer pay to the doctor or the clinic', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];

    expect(pay_actions($this->doctorHeaders, $id))->not->toContain('pay');
    pay($this->doctorHeaders, $id)->assertForbidden();
    expect(pay_actions($this->managerHeaders, $id))->not->toContain('pay');
    pay($this->managerHeaders, $id)->assertForbidden();
});

it('offers pay to an authorized guardian, not to a revoked one', function () {
    app('auth')->forgetGuards();
    $child = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $hold = $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->slots[0], 'patient_profile_id' => $child], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
    $id = $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    expect(pay_actions($this->headers, $id))->toContain('pay');

    Dependent::query()->where('dependent_patient_profile_id', $child)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);
    pay_read($this->headers, "appointments/{$id}")->assertNotFound();
    pay($this->headers, $id)->assertNotFound();
});
