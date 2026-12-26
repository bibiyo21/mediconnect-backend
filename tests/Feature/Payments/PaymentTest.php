<?php

use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Consultations\Contracts\ActiveConsultations;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Consultations\DTOs\AppointmentVisit;
use App\Modules\Patients\Models\Dependent;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayCheckout;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\DTOs\GatewayPayment;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;
use App\Modules\Payments\Exceptions\RefundNotDecidable;
use App\Modules\Payments\Gateways\DisabledPaymentGateway;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use App\Modules\Payments\Jobs\ProcessPaymentWebhook;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Jobs\ReconcilePayments;
use App\Modules\Payments\Jobs\VerifyPayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\CommissionRules;
use App\Modules\Payments\Services\FinanceActions;
use App\Modules\Payments\Services\PaymentLedger;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Payments\Services\SystemRefunds;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\MalwareScanner;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMalwareScanner;
use Tests\Support\RefundStateModel;
use Tests\Support\RefusingQueue;
use Tests\Support\ScriptedRefundProvider;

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

    expect(DB::table('payments')->first(['status', 'failure_code']))->toEqual((object) ['status' => 'FAILED', 'failure_code' => 'AMOUNT_MISMATCH'])
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        // The money that arrived is in suspense, at the amount received; nothing is owed to a doctor.
        ->and(ledger_lines())->toBe(['ADJUSTMENT GATEWAY_CLEARING D 100', 'ADJUSTMENT ADJUSTMENT C 100']);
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

it('keeps a refused refund FAILED, listed for reconciliation, logged, and never submitted again', function () {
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

    // Asked about from then on (review 6P-10 M-1), but nothing is submitted again.
    $provider = new ScriptedRefundProvider(fake_gateway());
    $provider->held = [(string) DB::table('refunds')->value('id') => 'FAILED'];
    app()->instance(PaymentGatewayInterface::class, $provider);
    $this->travel(1)->days();
    app()->call([new ReconcilePayments, 'handle']);
    expect($provider->submitted)->toBe([])->and(DB::table('refunds')->first(['status', 'send_attempt']))->toEqual((object) ['status' => 'FAILED', 'send_attempt' => 1])
        ->and(DB::table('refunds')->value('updated_at'))->toStartWith(now()->utc()->format('Y-m-d H:i'));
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
    $this->travel(23)->hours();
    app()->call([new ReconcilePayments, 'handle']);
    Queue::assertNotPushed(ProcessRefund::class);
    // Review 6P-6 m-2: from then on it is asked about once a day, so a late confirmation is not lost.
    $this->travel(2)->hours();
    app()->call([new ReconcilePayments, 'handle']);
    Queue::assertPushed(ProcessRefund::class, 1);
});

it('leaves a wrong captured amount to a person, even on a cancelled booking', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 100);

    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_1'))->assertOk();
    $this->travel(3)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('payments')->first(['status', 'failure_code']))->toEqual((object) ['status' => 'FAILED', 'failure_code' => 'AMOUNT_MISMATCH'])
        ->and(DB::table('refunds')->get(['reason_code', 'reason_note', 'status', 'amount'])->all())->toEqual([(object) ['reason_code' => 'SERVICE_ISSUE', 'reason_note' => 'AMOUNT_MISMATCH', 'status' => 'REQUESTED', 'amount' => 100]])
        ->and(DB::table('financial_ledger')->count())->toBe(2)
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

        public function cancelPayment(string $providerPaymentId): ?GatewayPayment
        {
            return $this->real->cancelPayment($providerPaymentId);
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

/*
 * Cancellation refunds (owner 2026-12-09): the cancel opens one REQUESTED refund, only a person with refunds.approve who is not part of it
 * decides, and money moves only after approval.
 */

/** @return array{appointment: string, payment: string, refund: string|null} a paid booking, then cancelled */
function paid_then_cancelled(array $headers, string $slotId, ?array $canceller = null, string $reason = 'OTHER'): array
{
    $booking = pay_booking($headers, $slotId);
    $payment = pay($headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_'.$payment)->assertOk();
    cancel_it($canceller ?? $headers, $booking['appointment'], $reason)->assertOk();

    return ['appointment' => $booking['appointment'], 'payment' => $payment, 'refund' => DB::table('refunds')->where('payment_id', $payment)->value('id')];
}

function cancel_it(array $headers, string $appointmentId, string $reason = 'OTHER', ?string $key = null, array $extra = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$appointmentId}/cancel", ['reason' => $reason, ...$extra], [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function decide(array $headers, string $refundId, string $decision = 'approve', ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/admin/refunds/{$refundId}/{$decision}", ['reason' => 'Checked the cancellation'], [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function refund_row(string $id): stdClass
{
    return DB::table('refunds')->where('id', $id)->first();
}

it('opens one refund request when a cancel records a full entitlement, and moves no money', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($payment, PaymentStatus::Paid)->assertOk();
    $key = (string) Str::uuid7();

    cancel_it($this->headers, $booking['appointment'], key: $key)->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
    cancel_it($this->headers, $booking['appointment'], key: $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    cancel_it($this->headers, $booking['appointment'])->assertStatus(409);
    app(ReconcilePayments::class)->handle();

    $refund = DB::table('refunds')->sole();
    expect($refund)->status->toBe('REQUESTED')->reason_code->toBe('PATIENT_CANCELLATION')->amount->toBe(65000)->requested_by->toBe($this->patient->id)->approved_by->toBeNull()
        ->and(fake_gateway()->refundsOf(provider_id($payment)))->toBe([])
        ->and(ledger_lines())->toHaveCount(2)
        ->and(DB::table('audit_logs')->where('action', 'refunds.requested')->value('actor_user_id'))->toBe($this->patient->id);
    pay_read($this->headers, "payments/{$payment}")->assertOk()->assertJsonPath('data.refund.status', 'REQUESTED');
});

it('records a clinic cancel as a doctor cancellation', function () {
    paid_then_cancelled($this->headers, $this->slots[0], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');

    expect(DB::table('refunds')->value('reason_code'))->toBe('DOCTOR_CANCELLATION');
});

it('asks for nothing when the policy gives nothing or nothing was paid', function () {
    $unpaid = pay_booking($this->headers, $this->slots[0]);
    cancel_it($this->headers, $unpaid['appointment'])->assertOk();

    $late = pay_booking($this->headers, $this->slots[2]);
    gateway_says(pay($this->headers, $late['appointment'])->json('data.id'), PaymentStatus::Paid, 'evt_l')->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-03-07 12:00', 'Asia/Manila'));
    $this->headers = session_for($this->patient);
    cancel_it($this->headers, $late['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');

    expect(DB::table('refunds')->count())->toBe(0)->and(DB::table('audit_logs')->where('action', 'refunds.not_requested')->count())->toBe(0);
});

/** @return array{appointment: string, payment: string} a paid booking whose snapshot holds this provider-cancel percentage */
function paid_with_percent(array $headers, string $slotId, ?int $percent, int $fee = 65000): array
{
    $booking = pay_booking($headers, $slotId);
    // A payment's amount never changes, so another one is booked before the payment is made.
    DB::table('appointments')->where('id', $booking['appointment'])->update(['fee_amount' => $fee]);
    $payment = pay($headers, $booking['appointment'])->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_'.$payment)->assertOk();
    $snapshot = $percent === null ? "policy_snapshot - 'doctor_cancel_refund_percent'" : "jsonb_set(policy_snapshot, '{doctor_cancel_refund_percent}', '{$percent}')";
    DB::table('appointments')->where('id', $booking['appointment'])->update(['policy_snapshot' => DB::raw($snapshot)]);

    return ['appointment' => $booking['appointment'], 'payment' => $payment];
}

it('opens a request for the snapshot percentage rounded down, and returns only that after approval', function () {
    // 33% of 65001 centavos is 21450.33.
    $case = paid_with_percent($this->headers, $this->slots[0], 33, 65001);
    $key = (string) Str::uuid7();

    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE', $key)->assertOk()->assertJsonPath('data.refund_eligibility', 'PARTIAL');
    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE', $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    app(CancellationRefunds::class)->openMissing();

    $refund = DB::table('refunds')->sole();
    expect($refund)->status->toBe('REQUESTED')->reason_code->toBe('DOCTOR_CANCELLATION')->amount->toBe(21450)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([])
        ->and(ledger_lines())->toHaveCount(2);

    [, $staff] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    // The approver sees the captured amount and the snapshot percentage to check the partial amount against (no extra query per row).
    $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonPath('data.0.captured_amount', ['amount' => 65001, 'currency' => 'PHP'])
        ->assertJsonPath('data.0.refund_percent', 33)->assertJsonPath('data.0.amount.amount', 21450);
    $approval = (string) Str::uuid7();
    decide($staff, $refund->id, key: $approval)->assertOk()->assertJsonPath('data.captured_amount.amount', 65001)->assertJsonPath('data.refund_percent', 33);
    decide($staff, $refund->id, key: $approval)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    app(SystemRefunds::class)->send($refund->id);
    app(ReconcilePayments::class)->handle();

    expect(refund_row($refund->id)->status)->toBe('SUCCEEDED')
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([21450])
        ->and(DB::table('payments')->where('id', $case['payment'])->first(['status', 'refunded_amount']))->status->toBe('PARTIALLY_REFUNDED')->refunded_amount->toBe(21450)
        ->and(array_slice(ledger_lines(), 2))->toBe([
            'ADJUSTMENT DOCTOR_PAYABLE D 21450', 'ADJUSTMENT REFUND_PAYABLE C 21450',
            'REFUND REFUND_PAYABLE D 21450', 'REFUND GATEWAY_CLEARING C 21450',
        ]);
});

it('opens nothing for a partial amount that rounds down to zero', function () {
    $case = paid_with_percent($this->headers, $this->slots[0], 1, 99);

    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk()->assertJsonPath('data.refund_eligibility', 'PARTIAL');

    expect(app(CancellationRefunds::class)->openMissing())->toBe(0)
        ->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'refunds.not_requested')->value('changes'))->toContain('ROUNDS_TO_ZERO');
});

it('leaves a partial entitlement manual when the snapshot carries no percentage', function () {
    config(['appointments.policy_defaults.doctor_cancel_refund_percent' => 50]); // the eligibility falls back to it; the amount must not
    $case = paid_with_percent($this->headers, $this->slots[0], null);

    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk()->assertJsonPath('data.refund_eligibility', 'PARTIAL');

    expect(app(CancellationRefunds::class)->openMissing())->toBe(0)
        ->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'refunds.not_requested')->value('changes'))->toContain('PARTIAL_PERCENT_UNKNOWN');
});

it('never approves more than was captured and not yet returned', function () {
    $case = paid_with_percent($this->headers, $this->slots[0], 50);
    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    DB::table('payments')->where('id', $case['payment'])->update(['refunded_amount' => 40000]); // 32500 asked, 25000 left
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $refund)->assertStatus(409)->assertJsonPath('reason_code', 'payment_not_refundable');

    expect(refund_row($refund)->status)->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
});

it('sends an approved refund once, with the doctor share released and the books balanced', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $case['refund'])->assertJsonPath('data.0.appointment_id', $case['appointment'])->assertJsonPath('data.0.can_decide', true)
        ->assertJsonPath('data.0.amount.amount', 65000)->assertJsonPath('data.0.captured_amount', ['amount' => 65000, 'currency' => 'PHP'])
        ->assertJsonPath('data.0.refund_percent', null)->assertJsonPath('data.0.cancellation', ['cancelled_by' => 'PATIENT', 'reason' => 'OTHER',
            'cancelled_at' => CarbonImmutable::parse(DB::table('appointment_status_history')->where('appointment_id', $case['appointment'])->where('to_status', 'CANCELLED')->value('occurred_at'))->utc()->toIso8601ZuluString(),
            'starts_at' => '2027-03-08T01:00:00Z', 'timezone' => 'Asia/Manila', 'refund_eligibility' => 'FULL']);
    $key = (string) Str::uuid7();

    decide($staff, $case['refund'], key: $key)->assertOk()->assertJsonPath('data.approved_by', $finance->id);
    decide($staff, $case['refund'], key: $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    decide($staff, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'already_decided');
    decide($staff, $case['refund'], 'reject')->assertStatus(409);
    (new ProcessRefund($case['refund']))->handle(app(SystemRefunds::class));
    app(ReconcilePayments::class)->handle();

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->decision_note->toBe('Checked the cancellation')
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([65000])
        ->and(DB::table('payments')->where('id', $case['payment'])->value('status'))->toBe('REFUNDED')
        ->and(ledger_lines())->toBe([
            'PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE DOCTOR_PAYABLE C 65000',
            'ADJUSTMENT DOCTOR_PAYABLE D 65000', 'ADJUSTMENT REFUND_PAYABLE C 65000',
            'REFUND REFUND_PAYABLE D 65000', 'REFUND GATEWAY_CLEARING C 65000',
        ])
        ->and(DB::table('audit_logs')->where('action', 'refunds.approved')->value('actor_user_id'))->toBe($finance->id)
        ->and((bool) DB::table('admin_activity_logs')->where('target_type', 'refund')->where('status_code', 200)->value('step_up_verified'))->toBeTrue()
        ->and(DB::table('notifications')->whereIn('type', ['payments.refund_approved', 'payments.refunded'])->count())->toBe(2);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.refund.status', 'SUCCEEDED')->assertJsonMissingPath('data.refund.decision_note');
});

it('keeps a rejected refund rejected: no money, no second request', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $case['refund'], 'reject')->assertOk()->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.can_decide', false);
    decide($staff, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'already_decided');
    app(ReconcilePayments::class)->handle();

    expect(app(CancellationRefunds::class)->openMissing())->toBe(0)
        ->and(DB::table('refunds')->count())->toBe(1)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([])
        ->and(ledger_lines())->toHaveCount(2)
        ->and(DB::table('audit_logs')->where('action', 'refunds.rejected')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'payments.refund_rejected')->count())->toBe(1);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.refund.status', 'REJECTED');
});

it('lets only a holder of refunds.approve with a fresh step-up decide, with a key and a reason', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    foreach ([$this->headers, $this->doctorHeaders, $this->managerHeaders, admin_session(Role::Admin)[1], admin_session(Role::SupportAgent)[1]] as $headers) {
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/admin/refunds', $headers)->assertForbidden();
        decide($headers, $case['refund'])->assertForbidden();
        decide($headers, $case['refund'], 'reject')->assertForbidden();
    }
    decide(admin_session(Role::FinanceOfficer, stepUp: false)[1], $case['refund'])->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
    [, $staff] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/refunds/{$case['refund']}/approve", ['reason' => 'Checked the cancellation'], $staff)->assertStatus(400);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/refunds/{$case['refund']}/approve", [], [...$staff, 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(422);
    decide($staff, (string) Str::uuid7())->assertNotFound();

    expect(refund_row($case['refund'])->status)->toBe('REQUESTED');
});

it('refuses the requester and the payer as approver, in the service and in PostgreSQL', function (string $column) {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    $column === 'requested_by'
        ? DB::table('refunds')->where('id', $case['refund'])->update(['requested_by' => $finance->id])
        : DB::table('payments')->where('id', $case['payment'])->update(['payer_user_id' => $finance->id]);

    decide($staff, $case['refund'])->assertForbidden();
    decide($staff, $case['refund'], 'reject')->assertForbidden();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonPath('data.0.can_decide', false);
    $requester = refund_row($case['refund'])->requested_by;
    foreach ([['status' => 'APPROVED', 'approved_by' => $requester, 'approved_at' => now()], ['status' => 'PROCESSING']] as $bad) {
        expect(fn () => DB::transaction(fn () => DB::table('refunds')->where('id', $case['refund'])->update($bad)))->toThrow(QueryException::class);
    }
    expect(refund_row($case['refund'])->status)->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
})->with(['requested_by', 'payer']);

it('retries an approved refund after the gateway does not answer, and does not count the wait for approval as overdue', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    $this->travel(4)->days();
    [, $staff] = admin_session(Role::FinanceOfficer);
    Queue::fake();
    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
    Queue::assertPushed(ProcessRefund::class);

    $real = fake_gateway();
    $down = Mockery::mock(PaymentGatewayInterface::class);
    $down->shouldReceive('key')->andReturn('fake');
    $down->shouldReceive('refundStatus')->andThrow(new PaymentsUnavailable);
    app()->instance(PaymentGatewayInterface::class, $down);
    expect(fn () => app(SystemRefunds::class)->send($case['refund']))->toThrow(PaymentsUnavailable::class);
    expect(refund_row($case['refund']))->status->toBe('PROCESSING')->needs_review_at->toBeNull();

    app()->instance(PaymentGatewayInterface::class, $real);
    app(SystemRefunds::class)->send($case['refund']);

    expect(refund_row($case['refund'])->status)->toBe('SUCCEEDED')->and($real->refundsOf(provider_id($case['payment'])))->toBe([65000])->and(ledger_lines())->toHaveCount(6);
});

it('keeps an approved refund the gateway refuses FAILED and flagged, with no posting', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'FAILED');

    expect(refund_row($case['refund'])->needs_review_at)->not->toBeNull()->and(ledger_lines())->toHaveCount(2)
        ->and(DB::table('payments')->where('id', $case['payment'])->value('status'))->toBe('PAID')
        ->and(DB::table('notifications')->where('type', 'payments.refund_failed')->count())->toBe(1);
});

it('approves nothing while no gateway can send it', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    [, $staff] = admin_session(Role::FinanceOfficer);
    app()->instance(PaymentGatewayInterface::class, new DisabledPaymentGateway);

    decide($staff, $case['refund'])->assertStatus(503);

    expect(refund_row($case['refund'])->status)->toBe('REQUESTED');
});

it('returns an extra payment only after Finance approves, also one captured after the booking money was refunded', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $first = pay($this->headers, $booking['appointment'])->json('data.id');
    DB::table('payments')->where('id', $first)->update(['status' => 'EXPIRED']);
    $second = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($second, PaymentStatus::Paid, 'evt_second')->assertOk();
    cancel_it($this->headers, $booking['appointment'])->assertOk();
    [, $staff] = admin_session(Role::FinanceOfficer);
    decide($staff, (string) DB::table('refunds')->value('id'))->assertOk()->assertJsonPath('data.status', 'SUCCEEDED');

    fake_gateway()->settle(provider_id($first), PaymentStatus::Paid);
    app(PaymentSettlement::class)->sync($first, ConfirmedVia::Reconciliation);

    $extra = DB::table('refunds')->where('payment_id', $first)->sole();
    expect($extra)->status->toBe('REQUESTED')->reason_code->toBe('SERVICE_ISSUE');
    app(ReconcilePayments::class)->handle();
    expect(fake_gateway()->refundsOf(provider_id($first)))->toBe([]);
    decide($staff, $extra->id)->assertOk()->assertJsonPath('data.status', 'SUCCEEDED');
    expect(fake_gateway()->refundsOf(provider_id($first)))->toBe([65000]);
});

it('opens requests for entitlements recorded earlier, once', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    DB::table('refunds')->delete();

    expect(app(CancellationRefunds::class)->openMissing())->toBe(1)
        ->and(app(CancellationRefunds::class)->openMissing())->toBe(0)
        ->and(DB::table('refunds')->sole())->payment_id->toBe($case['payment'])->status->toBe('REQUESTED')->requested_by->toBe($this->patient->id);
});

it('opens the partial request of a cancellation recorded before partial amounts, once', function () {
    $case = paid_with_percent($this->headers, $this->slots[0], 50);
    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk();
    $actor = DB::table('refunds')->value('requested_by');
    DB::table('refunds')->delete();
    $migration = require database_path('migrations/2026_12_11_003700_open_partial_cancellation_refund_requests.php');

    $migration->up();
    $migration->up();

    expect(DB::table('refunds')->sole())->payment_id->toBe($case['payment'])->status->toBe('REQUESTED')->amount->toBe(32500)
        ->reason_code->toBe('DOCTOR_CANCELLATION')->requested_by->toBe($actor)
        ->and(ledger_lines())->toHaveCount(2);
});

it('does not replay a stored response once the caller has lost the access it was given under (L-2)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $key = (string) Str::uuid7();
    cancel_it($this->managerHeaders, $booking['appointment'], 'DOCTOR_UNAVAILABLE', $key)->assertOk();
    cancel_it($this->managerHeaders, $booking['appointment'], 'DOCTOR_UNAVAILABLE', $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');

    DB::table('clinic_members')->where('clinic_id', $this->clinicId)->update(['status' => 'REMOVED', 'removed_at' => now()]);

    cancel_it($this->managerHeaders, $booking['appointment'], 'DOCTOR_UNAVAILABLE', $key)->assertForbidden()->assertJsonPath('code', 'IDEMPOTENCY_AUTHORITY_CHANGED')->assertJsonMissingPath('data.id');
});

it('does not replay an approval to someone who no longer holds the permission', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    $key = (string) Str::uuid7();
    decide($staff, $case['refund'], key: $key)->assertOk();

    $finance->removeRole(Role::FinanceOfficer->value);

    decide($staff, $case['refund'], key: $key)->assertForbidden();
});

it('does not replay a key stored without an authority stamp', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $key = (string) Str::uuid7();
    cancel_it($this->headers, $booking['appointment'], key: $key)->assertOk();
    DB::table('idempotency_keys')->where('key', $key)->update(['authority_hash' => null]);

    cancel_it($this->headers, $booking['appointment'], key: $key)->assertForbidden()->assertJsonPath('code', 'IDEMPOTENCY_AUTHORITY_CHANGED')->assertJsonMissingPath('data.id');
});

it('refuses the patient, a guardian, the doctor and the clinic as decider even when they hold refunds.approve', function (string $who) {
    // The clinic cancels and someone else is recorded as payer, so only the relationship under test makes the account conflicted.
    $case = paid_then_cancelled($this->headers, $this->slots[0], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');
    DB::table('payments')->where('id', $case['payment'])->update(['payer_user_id' => $this->doctor->user_id]);
    DB::table('refunds')->where('id', $case['refund'])->update(['requested_by' => null]);
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    $patientProfile = DB::table('appointments')->where('id', $case['appointment'])->value('patient_profile_id');
    match ($who) {
        'patient' => [PatientProfile::query()->where('user_id', $finance->id)->delete(), DB::table('patient_profiles')->where('id', $patientProfile)->update(['user_id' => $finance->id])],
        // A real authorization (with its consent record), re-pointed so the decider is the guardian of the appointment's patient.
        'guardian' => [$this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
            'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...session_for($this->patient), 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated(),
            Dependent::query()->sole()->forceFill(['guardian_patient_profile_id' => PatientProfile::factory()->create(['user_id' => $finance->id])->id, 'dependent_patient_profile_id' => $patientProfile])->save()],
        'doctor' => [DB::table('payments')->where('id', $case['payment'])->update(['payer_user_id' => $this->patient->id]),
            DB::table('doctor_profiles')->where('user_id', $this->doctor->user_id)->update(['user_id' => $finance->id])],
        'clinic' => [$finance->assignRole(Role::ClinicManager->value), DB::table('clinic_members')->where('clinic_id', $this->clinicId)->update(['user_id' => $finance->id])],
        // Stale: the membership row is still ACTIVE but the account no longer has the clinic role.
        'stale member' => [DB::table('clinic_members')->where('clinic_id', $this->clinicId)->update(['user_id' => $finance->id])],
        // Booked it, and no longer acts for the patient (review book13a B-2).
        'booker' => [DB::table('payments')->where('id', $case['payment'])->update(['payer_user_id' => $this->patient->id]),
            DB::table('appointments')->where('id', $case['appointment'])->update(['booked_by_user_id' => $finance->id])],
    };

    decide($staff, $case['refund'])->assertForbidden();
    decide($staff, $case['refund'], 'reject')->assertForbidden();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonPath('data.0.can_decide', false)->assertJsonPath('data.0.cancellation.cancelled_by', 'CLINIC');

    expect(refund_row($case['refund'])->status)->toBe('REQUESTED');
})->with(['patient', 'guardian', 'doctor', 'clinic', 'stale member', 'booker']);

it('lists refunds with as many queries for twenty as for one', function () {
    paid_then_cancelled($this->headers, $this->slots[0]);
    [, $staff] = admin_session(Role::FinanceOfficer);
    $list = function (int $rows) use ($staff): int {
        app('auth')->forgetGuards();

        return query_count(fn () => $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonCount($rows, 'data'));
    };
    $list(1);
    $one = $list(1);
    // A cancel frees the time, so it is booked again: twenty rows of different appointments.
    foreach (range(2, 20) as $i) {
        // The booking limits are per minute and are not what is measured here.
        Cache::flush();
        paid_then_cancelled($this->headers, $this->slots[0]);
    }

    expect($list(20))->toBe($one);
});

it('marks each row of a mixed page as the decision would', function () {
    $cases = [];
    foreach (range(0, 6) as $slot) {
        $cases[] = paid_then_cancelled($this->headers, $this->slots[$slot], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');
    }
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    DB::table('refunds')->update(['requested_by' => null]);
    $appointment = fn (int $i) => DB::table('appointments')->where('id', $cases[$i]['appointment']);
    PatientProfile::query()->where('user_id', $finance->id)->delete();
    $own = PatientProfile::factory()->create(['user_id' => $finance->id]);
    // 0: the decider is the payer; 1: requested it; 2: is the patient; 3: is the patient's guardian; 4: is the doctor;
    // 5: was once a member of the location; 6: has no part in it.
    DB::table('payments')->where('id', $cases[0]['payment'])->update(['payer_user_id' => $finance->id]);
    DB::table('refunds')->where('id', $cases[1]['refund'])->update(['requested_by' => $finance->id]);
    $appointment(2)->update(['patient_profile_id' => $own->id]);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...session_for($this->patient), 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated();
    $dependent = Dependent::query()->sole();
    $dependent->forceFill(['guardian_patient_profile_id' => $own->id])->save();
    $appointment(3)->update(['patient_profile_id' => $dependent->dependent_patient_profile_id]);
    [$other] = verified_doctor('0765432', 'ACTIVE');
    DB::table('doctor_profiles')->where('id', $other->id)->update(['user_id' => $finance->id]);
    $appointment(4)->update(['doctor_profile_id' => $other->id]);
    [$clinicId, $locationId] = clinic_with_manager('Reyes Clinic');
    DB::table('clinic_members')->where('clinic_id', $clinicId)->update(['user_id' => $finance->id]);
    $appointment(5)->update(['clinic_location_id' => $locationId]);

    app('auth')->forgetGuards();
    $listed = collect($this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->json('data'))->pluck('can_decide', 'id');

    foreach ($cases as $i => $case) {
        expect($listed[$case['refund']])->toBe($i === 6, "row {$i}");
        decide($staff, $case['refund'])->assertStatus($i === 6 ? 200 : 403);
    }
});

it('lets a removed clinic member, or one of another location, decide', function (string $how) {
    $case = paid_then_cancelled($this->headers, $this->slots[0], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');
    DB::table('refunds')->where('id', $case['refund'])->update(['requested_by' => null]);
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    DB::table('clinic_members')->where('clinic_id', $this->clinicId)->update(['user_id' => $finance->id, ...($how === 'removed'
        ? ['status' => 'REMOVED', 'removed_at' => now()]
        : ['clinic_location_id' => tap(ClinicLocation::query()->where('clinic_id', $this->clinicId)->firstOrFail()->replicate()->forceFill(['name' => 'Other branch']))->save()->id])]);

    decide($staff, $case['refund'])->assertOk();
})->with(['removed', 'other location']);

it('refunds a capture that gave the doctor no share without an adjustment', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->json('data.id');
    // Captured and confirmed without a capture posting, so there is no DOCTOR_PAYABLE line to release.
    fake_gateway()->settle(provider_id($payment), PaymentStatus::Paid);
    DB::table('payments')->where('id', $payment)->update(['status' => 'PAID', 'paid_at' => now()]);
    DB::table('appointments')->where('id', $booking['appointment'])->update(['status' => 'CONFIRMED']);
    cancel_it($this->headers, $booking['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, (string) DB::table('refunds')->value('id'))->assertOk()->assertJsonPath('data.status', 'SUCCEEDED');

    expect(ledger_lines())->toBe(['REFUND REFUND_PAYABLE D 65000', 'REFUND GATEWAY_CLEARING C 65000']);
});

it('opens a refund request for a late patient cancel after the doctor blocked the time (D-22a)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    gateway_says(pay($this->headers, $booking['appointment'])->json('data.id'), PaymentStatus::Paid)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-03-07 12:00', 'Asia/Manila')); // past the free-cancel cutoff
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/schedule-exceptions', ['exception_type' => 'SICK_LEAVE', 'starts_at' => '2027-03-08T00:00:00+08:00', 'ends_at' => '2027-03-08T23:59:00+08:00'], session_for(User::query()->findOrFail($this->doctor->user_id)))
        ->assertCreated()->assertJsonPath('data.affected_appointments', [$booking['appointment']]);

    cancel_it(session_for($this->patient), $booking['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');

    expect(DB::table('refunds')->sole())->status->toBe('REQUESTED')->reason_code->toBe('PATIENT_CANCELLATION')->amount->toBe(65000);
});

it('previews exactly what the patient cancel then records and asks for, writing nothing', function (string $at, bool $flagged, ?string $kept, bool $paid, ?string $eligibility, ?int $amount, ?string $until) {
    $booking = pay_booking($this->headers, $this->slots[0]); // Monday 09:00; free cancel until Sunday 09:00 Manila
    if ($paid) {
        DB::table('appointments')->where('id', $booking['appointment'])->update(['fee_amount' => 65001]);
        $payment = pay($this->headers, $booking['appointment'])->json('data.id');
        gateway_says($payment, PaymentStatus::Paid)->assertOk();
        // The amount must come from the captured payment, not from the booked fee.
        DB::table('appointments')->where('id', $booking['appointment'])->update(['fee_amount' => 65000]);
    }
    DB::table('appointments')->where('id', $booking['appointment'])->update(['needs_rescheduling' => $flagged, 'free_cancel_until' => $kept]);
    $this->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));
    $patient = session_for($this->patient);

    DB::enableQueryLog();
    $preview = pay_read($patient, "appointments/{$booking['appointment']}")->assertOk()->json('data.cancellation_preview');
    $writes = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql) => preg_match('/^(insert|update|delete)|for update/i', $sql) === 1 && preg_match('/"(appointment\w*|payment\w*|refunds|financial_ledger|audit_logs)"/', $sql) === 1);
    DB::disableQueryLog();

    expect($writes->all())->toBe([])->and($preview)->toBe([
        'refund_eligibility' => $eligibility,
        'refund_request_amount' => $amount === null ? null : ['amount' => $amount, 'currency' => 'PHP'],
        'free_cancel_until' => $until,
    ]);

    cancel_it($patient, $booking['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', $preview['refund_eligibility']);
    expect(DB::table('refunds')->value('amount'))->toBe($preview['refund_request_amount']['amount'] ?? null);
    expect(pay_read($patient, "appointments/{$booking['appointment']}")->json('data.cancellation_preview'))->toBeNull();
})->with([
    'before the cutoff' => ['2027-03-05 12:00', false, null, true, 'FULL', 65001, '2027-03-07T01:00:00Z'],
    'at the cutoff' => ['2027-03-07 09:00', false, null, true, 'FULL', 65001, '2027-03-07T01:00:00Z'],
    'past the cutoff' => ['2027-03-07 09:00:01', false, null, true, 'NONE', null, '2027-03-07T01:00:00Z'],
    'flagged before the cutoff (D-22a)' => ['2027-03-05 12:00', true, null, true, 'FULL', 65001, '2027-03-08T01:00:00Z'],
    'flagged past the cutoff (D-22a)' => ['2027-03-08 08:59', true, null, true, 'FULL', 65001, '2027-03-08T01:00:00Z'],
    'kept cutoff (D-22b)' => ['2027-03-05 12:00', false, '2027-03-04T00:00:00Z', true, 'NONE', null, '2027-03-04T00:00:00Z'],
    'kept cutoff, flagged' => ['2027-03-05 12:00', true, '2027-03-04T00:00:00Z', true, 'FULL', 65001, '2027-03-08T01:00:00Z'],
    'unpaid' => ['2027-03-03 10:05', false, null, false, null, null, null],
]);

it('cancels nothing when the refund outcome is no longer the one the caller was shown', function () {
    $booking = pay_booking($this->headers, $this->slots[0]); // Monday 09:00; free cancel until Sunday 09:00 Manila
    $id = $booking['appointment'];
    gateway_says(pay($this->headers, $id)->json('data.id'), PaymentStatus::Paid)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-03-07 09:00:00', 'Asia/Manila'));
    $patient = session_for($this->patient);
    $shown = pay_read($patient, "appointments/{$id}")->json('data.cancellation_preview.refund_eligibility');
    expect($shown)->toBe('FULL');
    $history = DB::table('appointment_status_history')->count();
    $expecting = fn (?string $value, string $key) => cancel_it($patient, $id, key: $key, extra: ['expected_refund_eligibility' => $value]);

    // Also wrong in the patient's favour, and "nothing to refund" on a paid booking.
    foreach (['NONE', 'PARTIAL', null] as $wrong) {
        $expecting($wrong, (string) Str::uuid7())->assertStatus(409)->assertJsonPath('reason_code', 'refund_changed');
    }
    $expecting('MAYBE', (string) Str::uuid7())->assertStatus(422);

    $this->travelTo(CarbonImmutable::parse('2027-03-07 09:00:01', 'Asia/Manila'));
    $key = (string) Str::uuid7();
    $expecting($shown, $key)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'refund_changed');
    $expecting($shown, $key)->assertStatus(409)->assertJsonPath('reason_code', 'refund_changed');
    expect(DB::table('appointments')->first(['status', 'refund_eligibility']))->toEqual((object) ['status' => 'CONFIRMED', 'refund_eligibility' => null])
        ->and(DB::table('appointment_status_history')->count())->toBe($history)
        ->and(DB::table('refunds')->count())->toBe(0);

    $expecting('NONE', (string) Str::uuid7())->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', 'NONE');
    // A booking that can no longer be cancelled keeps its own refusal.
    $expecting('FULL', (string) Str::uuid7())->assertStatus(409)->assertJsonMissingPath('reason_code');
});

it('cancels when the expected outcome still holds', function (bool $paid, ?string $expected) {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    if ($paid) {
        gateway_says(pay($this->headers, $id)->json('data.id'), PaymentStatus::Paid)->assertOk();
    }

    cancel_it($this->headers, $id, extra: ['expected_refund_eligibility' => $expected])->assertOk()->assertJsonPath('data.refund_eligibility', $expected);
})->with(['paid, FULL' => [true, 'FULL'], 'unpaid, nothing to refund' => [false, null]]);

it('previews only the money a cancel would ask for', function (string $case, ?string $eligibility, ?int $amount) {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    $first = pay($this->headers, $id)->json('data.id');
    if ($case === 'earlier refund') {
        gateway_says($first, PaymentStatus::Paid)->assertOk();
        $refund = new Refund;
        $refund->forceFill(['payment_id' => $first, 'amount' => 100, 'currency' => 'PHP', 'reason_code' => 'SERVICE_ISSUE', 'status' => 'REQUESTED'])->save();
    } elseif ($case === 'duplicate capture') {
        gateway_says($first, PaymentStatus::Failed);
        DB::table('appointments')->where('id', $id)->update(['fee_amount' => 65001]);
        $second = pay($this->headers, $id)->json('data.id');
        gateway_says($second, PaymentStatus::Paid, 'evt_2')->assertOk();
        gateway_says($first, PaymentStatus::Paid, 'evt_3')->assertOk();
    } else {
        fake_gateway()->settle(provider_id($first), PaymentStatus::Paid, 100);
        post_webhook(...fake_gateway()->webhook(provider_id($first), 'payment.paid', 'evt_1'))->assertOk();
        expect(DB::table('payments')->value('failure_code'))->toBe('AMOUNT_MISMATCH');
        if ($case === 'amount mismatch, confirmed by hand') {
            DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
        }
    }
    $refunds = DB::table('refunds')->count();

    $preview = pay_read($this->headers, "appointments/{$id}")->assertOk()->json('data.cancellation_preview');
    expect($preview['refund_eligibility'])->toBe($eligibility)->and($preview['refund_request_amount']['amount'] ?? null)->toBe($amount);

    cancel_it($this->headers, $id, extra: ['expected_refund_eligibility' => $eligibility])->assertOk();
    expect(DB::table('refunds')->count())->toBe($refunds + ($amount === null ? 0 : 1))
        ->and(DB::table('refunds')->where('reason_code', 'PATIENT_CANCELLATION')->value('amount'))->toBe($amount);
})->with([
    'earlier refund' => ['earlier refund', 'FULL', null],
    'duplicate capture' => ['duplicate capture', 'FULL', 65001],
    'amount mismatch' => ['amount mismatch', null, null],
    'amount mismatch, confirmed by hand' => ['amount mismatch, confirmed by hand', 'FULL', null],
]);

/*
 * Commission (D-21, owner 2026-12-09): rules are seeded only, start at 0%, the platform bears the gateway fee. The rule used is
 * snapshotted on the payment at capture; a refund returns the commission in proportion to the refunded share.
 */

/** Ends the seeded PLATFORM rule on the day before the test clock and starts a new one, as a rate change would. */
function set_platform_rate(?int $basisPoints, ?int $fixed = null): void
{
    DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->whereNull('effective_until')->update(['effective_until' => '2027-03-02 00:00:00+00']);
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'rate_basis_points' => $basisPoints, 'fixed_amount' => $fixed,
        'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2027-03-02 00:00:00+00']);
}

/** @return array<string, int> net credit (credit minus debit) per account, and the grand total of debits minus credits */
function ledger_balances(): array
{
    $rows = DB::table('financial_ledger')->selectRaw("account_type, SUM(CASE WHEN direction = 'C' THEN amount ELSE -amount END)::bigint AS net")->groupBy('account_type')->orderBy('account_type')->pluck('net', 'account_type')->all();
    $rows = array_map('intval', $rows);
    ksort($rows);
    $rows['TOTAL'] = array_sum($rows);

    return $rows;
}

function approve_and_send(string $refundId): void
{
    [, $staff] = admin_session(Role::FinanceOfficer);
    decide($staff, $refundId)->assertOk();
    app(SystemRefunds::class)->send($refundId);
    app(ReconcilePayments::class)->handle();
}

function provider_percent_rule(PayableAppointment $of, string $scope, int $bps, ?string $from = null, ?string $until = null, string $currency = 'PHP'): string
{
    $id = (string) Str::uuid7();
    DB::table('platform_commissions')->insert(['id' => $id, 'scope_type' => $scope, 'scope_id' => match ($scope) {
        'SERVICE' => $of->doctorServiceId, 'DOCTOR' => $of->doctorProfileId, 'CLINIC' => $of->clinicId, default => null
    },
        'rate_basis_points' => $bps, 'currency' => $currency, 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => $from ?? '2000-01-01 00:00:00+00', 'effective_until' => $until]);

    return $id;
}

it('seeds one PLATFORM rule at 0 basis points with the platform bearing the gateway fee, and posts no commission at 0%', function () {
    $rule = DB::table('platform_commissions')->sole();
    expect($rule)->scope_type->toBe('PLATFORM')->scope_id->toBeNull()->rate_basis_points->toBe(0)->gateway_fee_bearer->toBe('PLATFORM');

    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_zero')->assertOk();

    expect(DB::table('payment_commission_snapshots')->where('payment_id', $payment)->first())
        ->platform_commission_id->toBe($rule->id)->scope_type->toBe('PLATFORM')->rate_basis_points->toBe(0)->gateway_fee_bearer->toBe('PLATFORM')
        ->captured_amount->toBe(65000)->commission_amount->toBe(0)
        ->and(ledger_lines())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE DOCTOR_PAYABLE C 65000'])
        ->and(DB::table('payment_transactions')->whereIn('transaction_type', ['COMMISSION', 'REVERSAL'])->count())->toBe(0);
});

it('chooses the most specific rule in force: service, then doctor, then clinic, then platform', function () {
    $of = new PayableAppointment((string) Str::uuid7(), (string) Str::uuid7(), AppointmentStatus::PendingPayment, 65000, 'PHP', null, (string) Str::uuid7(), (string) Str::uuid7());
    $rules = app(CommissionRules::class);
    $at = CarbonImmutable::now();
    $bps = fn (?PayableAppointment $x = null) => $rules->resolve($x ?? $of, 'PHP', $at)?->rate_basis_points;
    $online = new PayableAppointment($of->id, $of->doctorProfileId, $of->status, 65000, 'PHP', null, null, $of->doctorServiceId);

    expect($bps())->toBe(0); // only the seeded platform rule
    provider_percent_rule($of, 'CLINIC', 1000);
    expect($bps())->toBe(1000)->and($bps($online))->toBe(0); // an online booking has no clinic
    provider_percent_rule($of, 'DOCTOR', 500);
    expect($bps())->toBe(500)->and($bps($online))->toBe(500);
    provider_percent_rule($of, 'SERVICE', 200);
    expect($bps())->toBe(200)->and($bps($online))->toBe(200);
    $other = new PayableAppointment($of->id, (string) Str::uuid7(), $of->status, 65000, 'PHP', null, (string) Str::uuid7(), (string) Str::uuid7());
    expect($bps($other))->toBe(0)->and($rules->resolve($of, 'USD', $at))->toBeNull();
});

it('applies a rule only inside its dates, and the later rule of a scope once the earlier one ends', function () {
    $of = new PayableAppointment((string) Str::uuid7(), (string) Str::uuid7(), AppointmentStatus::PendingPayment, 65000, 'PHP', null, null, null);
    provider_percent_rule($of, 'DOCTOR', 700, '2027-03-01 00:00:00+00', '2027-04-01 00:00:00+00');
    provider_percent_rule($of, 'DOCTOR', 900, '2027-04-01 00:00:00+00');
    provider_percent_rule($of, 'DOCTOR', 100, '1999-01-01 00:00:00+00', '2000-01-01 00:00:00+00');
    $rules = app(CommissionRules::class);
    $rate = fn (string $at) => $rules->resolve($of, 'PHP', CarbonImmutable::parse($at))?->rate_basis_points;

    expect($rate('2027-02-28 23:59:59+00'))->toBe(0)->and($rate('2027-03-01 00:00:00+00'))->toBe(700)->and($rate('2027-03-31 23:59:59+00'))->toBe(700)
        ->and($rate('2027-04-01 00:00:00+00'))->toBe(900)->and($rate('1999-06-01 00:00:00+00'))->toBe(100);
});

it('refuses overlapping rules of one scope, out-of-range rates, changed terms and deleted rules', function () {
    $of = new PayableAppointment((string) Str::uuid7(), (string) Str::uuid7(), AppointmentStatus::PendingPayment, 65000, 'PHP', null, null, null);
    $id = provider_percent_rule($of, 'DOCTOR', 700, '2027-03-01 00:00:00+00', '2027-04-01 00:00:00+00');
    $refused = function (callable $do): string {
        try {
            DB::transaction($do);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'none';
    };

    expect($refused(fn () => provider_percent_rule($of, 'DOCTOR', 800, '2027-03-15 00:00:00+00')))->toBe('23P01')
        ->and($refused(fn () => provider_percent_rule($of, 'CLINIC', 10001)))->toBe('23514')
        ->and($refused(fn () => DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC', 'scope_id' => null, 'rate_basis_points' => 1, 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2000-01-01 00:00:00+00'])))->toBe('23514')
        ->and($refused(fn () => DB::table('platform_commissions')->where('id', $id)->update(['rate_basis_points' => 0])))->not->toBe('none')
        ->and($refused(fn () => DB::table('platform_commissions')->where('id', $id)->delete()))->not->toBe('none')
        ->and($refused(fn () => DB::table('platform_commissions')->where('id', $id)->update(['effective_until' => '2027-03-20 00:00:00+00'])))->toBe('none');
});

it('posts commission at capture and returns it in proportion on a partial refund, with a balanced ledger at every step', function () {
    set_platform_rate(333); // 65000 × 3.33% = 2164.5, kept at 2164
    $case = paid_with_percent($this->headers, $this->slots[0], 33);
    expect(ledger_lines())->toBe([
        'PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE DOCTOR_PAYABLE C 65000',
        'COMMISSION DOCTOR_PAYABLE D 2164', 'COMMISSION PLATFORM_COMMISSION C 2164',
    ])->and(ledger_balances())->toBe(['DOCTOR_PAYABLE' => 62836, 'GATEWAY_CLEARING' => -65000, 'PLATFORM_COMMISSION' => 2164, 'TOTAL' => 0]);

    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk();
    $refund = DB::table('refunds')->sole();
    approve_and_send($refund->id);

    // 33% of 65000 = 21450 refunded. Commission returned = floor(2164 × 21450 / 65000) = 714; the platform keeps 1450.
    expect(refund_row($refund->id)->status)->toBe('SUCCEEDED')->and($refund->amount)->toBe(21450)
        ->and(array_slice(ledger_lines(), 4))->toBe([
            'REVERSAL PLATFORM_COMMISSION D 714', 'REVERSAL DOCTOR_PAYABLE C 714',
            'ADJUSTMENT DOCTOR_PAYABLE D 21450', 'ADJUSTMENT REFUND_PAYABLE C 21450',
            'REFUND REFUND_PAYABLE D 21450', 'REFUND GATEWAY_CLEARING C 21450',
        ])
        // Gateway holds 43550 for us: the platform's 1450 and the doctor's 42100. No money created or lost.
        ->and(ledger_balances())->toBe(['DOCTOR_PAYABLE' => 42100, 'GATEWAY_CLEARING' => -43550, 'PLATFORM_COMMISSION' => 1450, 'REFUND_PAYABLE' => 0, 'TOTAL' => 0])
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->value('reverses_transaction_id'))
        ->toBe(DB::table('payment_transactions')->where('transaction_type', 'COMMISSION')->value('id'));
});

it('returns all of the commission on a full refund and leaves nothing with the platform or the doctor', function () {
    set_platform_rate(1000, 25); // 6500 + 25 fixed = 6525
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    approve_and_send($case['refund']);

    expect(DB::table('payment_commission_snapshots')->where('payment_id', $case['payment'])->value('commission_amount'))->toBe(6525)
        ->and(array_slice(ledger_lines(), 4, 2))->toBe(['REVERSAL PLATFORM_COMMISSION D 6525', 'REVERSAL DOCTOR_PAYABLE C 6525'])
        ->and(ledger_balances())->toBe(['DOCTOR_PAYABLE' => 0, 'GATEWAY_CLEARING' => 0, 'PLATFORM_COMMISSION' => 0, 'REFUND_PAYABLE' => 0, 'TOTAL' => 0]);
});

it('keeps the rule of the capture when rules change later, and refuses to change a snapshot', function () {
    set_platform_rate(1000);
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    // The rate is raised to 50% after the capture; the refund still uses the 10% that was applied.
    DB::table('platform_commissions')->whereNull('effective_until')->where('rate_basis_points', 1000)->update(['effective_until' => '2027-03-03 00:00:01+00']);
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'rate_basis_points' => 5000, 'gateway_fee_bearer' => 'DOCTOR', 'effective_from' => '2027-03-03 00:00:01+00']);
    $snapshot = fn () => DB::table('payment_commission_snapshots')->where('payment_id', $case['payment'])->first();
    $before = $snapshot();

    approve_and_send($case['refund']);

    expect($snapshot())->toEqual($before)->and($before)->rate_basis_points->toBe(1000)->commission_amount->toBe(6500)->gateway_fee_bearer->toBe('PLATFORM')
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->value('amount'))->toBe(6500)
        ->and(ledger_balances())->toBe(['DOCTOR_PAYABLE' => 0, 'GATEWAY_CLEARING' => 0, 'PLATFORM_COMMISSION' => 0, 'REFUND_PAYABLE' => 0, 'TOTAL' => 0]);
    foreach ([fn () => DB::table('payment_commission_snapshots')->update(['commission_amount' => 0]), fn () => DB::table('payment_commission_snapshots')->delete()] as $change) {
        expect(fn () => DB::transaction($change))->toThrow(QueryException::class);
    }
});

it('posts commission and its reversal once, however often they are asked for', function () {
    set_platform_rate(500);
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    $payment = Payment::query()->findOrFail($case['payment']);
    $appointment = app(PayableAppointments::class)->find($case['appointment']);
    gateway_says($case['payment'], PaymentStatus::Paid, 'evt_again')->assertOk(); // a second delivery of the same capture
    approve_and_send($case['refund']);

    $rules = app(CommissionRules::class);
    expect($rules->snapshot($payment, $appointment))->toBe(3250)->and($rules->snapshot($payment, $appointment))->toBe(3250)
        ->and(DB::table('payment_commission_snapshots')->where('payment_id', $case['payment'])->count())->toBe(1)
        ->and(DB::table('payment_transactions')->where('transaction_type', 'COMMISSION')->count())->toBe(1)
        ->and($rules->reversalFor($case['payment'], $case['refund'], 65000))->toBe(0) // already returned for this refund
        ->and(fn () => DB::transaction(fn () => app(PaymentLedger::class)->commission($payment, $appointment->doctorProfileId, 3250)))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => app(PaymentLedger::class)->releaseDoctorShare(Refund::query()->findOrFail($case['refund']), 'again')))->toThrow(QueryException::class);
    expect(DB::table('payment_transactions')->whereIn('transaction_type', ['COMMISSION', 'REVERSAL'])->count())->toBe(2)
        ->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('owes no commission on money that goes straight back to the payer', function () {
    set_platform_rate(1000);
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    gateway_says($case['payment'], PaymentStatus::Paid, 'evt_cancelled')->assertOk();
    app(ReconcilePayments::class)->handle();

    expect(DB::table('payment_commission_snapshots')->count())->toBe(0)
        ->and(ledger_lines())->toBe(['PAYMENT_CAPTURE GATEWAY_CLEARING D 65000', 'PAYMENT_CAPTURE REFUND_PAYABLE C 65000', 'REFUND REFUND_PAYABLE D 65000', 'REFUND GATEWAY_CLEARING C 65000']);
});

it('returns commission by the same rule across many refunds of one payment: never more than taken, all of it once everything is refunded', function () {
    mt_srand(81);
    for ($i = 0; $i < 300; $i++) {
        $captured = mt_rand(1, 5_000_000);
        $commission = mt_rand(0, $captured);
        $cuts = [0, $captured];
        for ($n = mt_rand(0, 4); $n > 0; $n--) {
            $cuts[] = mt_rand(0, $captured);
        }
        sort($cuts);
        $before = 0;
        $returned = 0;
        for ($k = 1; $k < count($cuts); $k++) {
            $refund = $cuts[$k] - $cuts[$k - 1];
            if ($refund === 0) {
                continue;
            }
            $part = CommissionRules::reversal($commission, $captured, $before, $refund, $returned);
            expect($part)->toBeGreaterThanOrEqual(0)->and($part)->toBeLessThanOrEqual($refund);
            $before += $refund;
            $returned += $part;
            expect($returned)->toBeLessThanOrEqual($commission);
        }
        expect($before)->toBe($captured)->and($returned)->toBe($commission);
    }
    // No overflow on large amounts (centavos near the 64-bit limit divided in parts).
    expect(CommissionRules::share(9_000_000_000_000_000_000, 5000, 10000))->toBe(4_500_000_000_000_000_000);
    // The reversal's own product (commission × refunded) passes 64 bits from about 30 million PHP: it must not overflow.
    expect(CommissionRules::share(4_000_000_000, 4_000_000_000, 5_000_000_000))->toBe(3_200_000_000)
        ->and(CommissionRules::reversal(4_000_000_000, 5_000_000_000, 0, 5_000_000_000, 0))->toBe(4_000_000_000)
        ->and(CommissionRules::share(PHP_INT_MAX, PHP_INT_MAX - 1, PHP_INT_MAX))->toBe(PHP_INT_MAX - 1);
});

it('counts only cancellation refunds and reversals of the commission posting when returning commission', function () {
    set_platform_rate(1000); // 6500 on 65000
    $case = paid_then_cancelled($this->headers, $this->slots[0]);
    $payment = Payment::query()->findOrFail($case['payment']);
    $commissionTx = DB::table('payment_transactions')->where('payment_id', $payment->id)->where('transaction_type', 'COMMISSION')->value('id');
    $captureTx = DB::table('payment_transactions')->where('payment_id', $payment->id)->where('transaction_type', 'PAYMENT_CAPTURE')->value('id');
    $now = now();
    // An earlier ADMIN refund of half the payment never released the doctor's share, so it must not count towards the commission returned.
    DB::table('refunds')->insert(['id' => (string) Str::uuid7(), 'payment_id' => $payment->id, 'amount' => 32500, 'currency' => 'PHP', 'reason_code' => 'ADMIN', 'status' => 'SUCCEEDED',
        'approved_by' => DB::table('users')->value('id'), 'approved_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    // A reversal of some other posting of the payment is not a return of commission.
    DB::table('payment_transactions')->insert(['id' => (string) Str::uuid7(), 'transaction_type' => 'REVERSAL', 'payment_id' => $payment->id, 'amount' => 100, 'currency' => 'PHP',
        'occurred_at' => $now, 'reverses_transaction_id' => $captureTx]);

    expect($commissionTx)->not->toBeNull()
        ->and(app(CommissionRules::class)->reversalFor($payment->id, $case['refund'], 32500))->toBe(3250);
});

it('prices a fixed-amount-only rule at the fixed amount, and charges nothing when no rule is in force', function () {
    set_platform_rate(null, 1200);
    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_fixed')->assertOk();
    expect(DB::table('payment_commission_snapshots')->where('payment_id', $payment)->first())
        ->rate_basis_points->toBeNull()->fixed_amount->toBe(1200)->commission_amount->toBe(1200)->gateway_fee_bearer->toBe('PLATFORM')
        ->and(ledger_lines())->toContain('COMMISSION PLATFORM_COMMISSION C 1200');

    DB::table('platform_commissions')->whereNull('effective_until')->update(['effective_until' => '2027-03-02 00:00:01+00']);
    $second = pay_booking($this->headers, $this->slots[1]);
    $other = pay($this->headers, $second['appointment'])->json('data.id');
    gateway_says($other, PaymentStatus::Paid, 'evt_norule')->assertOk();
    expect(DB::table('payment_commission_snapshots')->where('payment_id', $other)->first())
        ->platform_commission_id->toBeNull()->scope_type->toBeNull()->commission_amount->toBe(0)->gateway_fee_bearer->toBe('PLATFORM');
});

it('refuses to roll the commission tables back once a commission has been posted', function () {
    set_platform_rate(1000);
    paid_with_percent($this->headers, $this->slots[0], 10);
    $migration = require base_path('database/migrations/2026_12_12_003800_create_platform_commissions.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'COMMISSION postings exist')
        ->and(Schema::hasTable('payment_commission_snapshots'))->toBeTrue();
});

it('writes no money record when an unsigned webhook is refused, and none when a refund is decided without the right (exit tests)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($id), PaymentStatus::Paid);
    [$body] = fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1');

    post_webhook($body, 'forged')->assertUnauthorized();
    expect(DB::table('financial_ledger')->count())->toBe(0)
        ->and(DB::table('payment_transactions')->count())->toBe(0)
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT');

    post_webhook(...fake_gateway()->webhook(provider_id($id), 'payment.paid', 'evt_1'))->assertOk();
    $case = paid_then_cancelled($this->headers, $this->slots[1] ?? $this->slots[0]);
    $before = [DB::table('financial_ledger')->count(), DB::table('refunds')->where('status', '!=', 'REQUESTED')->count()];
    foreach ([$this->headers, $this->doctorHeaders, admin_session(Role::SupportAgent)[1]] as $headers) {
        app('auth')->forgetGuards();
        decide($headers, $case['refund'])->assertForbidden();
    }
    expect([DB::table('financial_ledger')->count(), DB::table('refunds')->where('status', '!=', 'REQUESTED')->count()])->toBe($before)
        ->and(refund_row($case['refund'])->status)->toBe('REQUESTED');
});

/*
 * Completion (HAG-89). COMPLETED is reached the way production reaches it: on the day, the clinic desk checks the patient in and the treating
 * doctor completes the visit (POST /appointments/{id}/complete). Nothing below sets a status with a fixture, except where a test says so.
 */
function appt_act(array $headers, string $id, string $action, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/{$action}", $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

/** @return array<string, string> the doctor's own session (a DOCTOR holds appointments.complete for their own appointments) */
function doctor_session(object $test): array
{
    return session_for($test->doctor->user->refresh());
}

/** On the appointment's day the doctor checks the patient in and completes the visit. Leaves the clock at the completion and returns it. */
function visit_completed(object $test, string $appointmentId, string $time = '2027-03-08 09:10'): CarbonImmutable
{
    $test->travelTo(CarbonImmutable::parse($time, 'Asia/Manila'));
    $doctor = doctor_session($test);
    appt_act($doctor, $appointmentId, 'check-in')->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');
    appt_act($doctor, $appointmentId, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    // The fake gateway forgets a payment after seven days; the payout hold is three, so keep its state fresh for what comes next.
    foreach (DB::table('payments')->where('payable_id', $appointmentId)->pluck('provider_payment_id') as $providerId) {
        fake_gateway()->settleRefunds((string) $providerId, 'SUCCEEDED');
    }

    return CarbonImmutable::now();
}

it('pays a doctor end to end on the real path: book, pay, check in, complete, hold, payout create, approve, verify, mark paid, ledger balanced', function () {
    config(['payouts.account_change_hold_hours' => 0]);
    set_platform_rate(1000); // 10% of 65,000
    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($payment, PaymentStatus::Paid)->assertOk();
    $doctorId = $this->doctor->id;
    [, $early] = admin_session(Role::FinanceOfficer);
    expect(DB::table('payments')->where('id', $payment)->value('status'))->toBe('PAID')
        ->and(withdrawable($early, $doctorId))->toBe(0); // not completed: nothing to pay out yet

    $completedAt = visit_completed($this, $booking['appointment']);
    expect(DB::table('appointment_status_history')->where('appointment_id', $booking['appointment'])->where('to_status', 'COMPLETED')->count())->toBe(1);

    // The hold counts from the completion row: not a second before 72 hours, then payable. (A sign-in moves the clock, so sessions are made early.)
    $this->travelTo($completedAt->addDays(3)->subSeconds(90));
    [$maker, $checker] = finance_pair();
    $this->travelTo($completedAt->addDays(3)->subSecond());
    expect(withdrawable($maker, $doctorId))->toBe(0);
    $this->travelTo($completedAt->addDays(3));
    expect(po_read("admin/doctors/{$doctorId}/payout-account", $maker)->json('data.withdrawable'))->toBe(['amount' => 58500, 'currency' => 'PHP', 'completed' => 58500, 'kept' => 0]);

    set_account($maker, $doctorId)->assertOk();
    verify_account($checker, $doctorId)->assertOk();
    $payout = po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $doctorId, 'amount' => 58500])->assertCreated()->json('data.id');
    expect(withdrawable($maker, $doctorId))->toBe(0); // reserved at creation
    po('POST', "admin/payouts/{$payout}/approve", $checker, ['reason' => 'Checked the amount and account'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
    po('POST', "admin/payouts/{$payout}/mark-paid", $maker, ['bank_reference' => 'BDO-E2E-0001'])->assertOk()->assertJsonPath('data.status', 'PAID');

    expect(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(0)
        ->and(account_balance('PAYOUT_CLEARING', $doctorId))->toBe(0)
        ->and(payout_lines())->toBe(['PAYOUT DOCTOR_PAYABLE D 58500', 'PAYOUT PAYOUT_CLEARING C 58500', 'PAYOUT_SETTLEMENT PAYOUT_CLEARING D 58500', 'PAYOUT_SETTLEMENT GATEWAY_CLEARING C 58500'])
        ->and(withdrawable($maker, $doctorId))->toBe(0)
        ->and(ledger_balances()['TOTAL'])->toBe(0);
});

/*
 * HAG-86 (owner, 2026-12-09): money the doctor keeps from a cancelled or no-show appointment is payable after the hold counted from that event,
 * with no refund still open. These tests drive the real cancel, refund and no-show paths; nothing about those states is a fixture.
 */
function finance_pair(): array
{
    return [admin_session(Role::FinanceOfficer)[1], admin_session(Role::FinanceOfficer)[1]];
}

function pay_out_all(array $maker, array $checker, string $doctorId, int $amount, string $reference): void
{
    set_account($maker, $doctorId)->assertOk();
    verify_account($checker, $doctorId)->assertOk();
    $payout = po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $doctorId, 'amount' => $amount])->assertCreated()->json('data.id');
    po('POST', "admin/payouts/{$payout}/approve", $checker, ['reason' => 'Checked the amount and account'])->assertOk();
    po('POST', "admin/payouts/{$payout}/mark-paid", $maker, ['bank_reference' => $reference])->assertOk()->assertJsonPath('data.status', 'PAID');
}

it('pays the remainder after a partial refund once the refund has settled and the hold has passed (kept money)', function () {
    config(['payouts.account_change_hold_hours' => 0]);
    set_platform_rate(1000);
    $case = paid_with_percent($this->headers, $this->slots[0], 10);
    cancel_it($this->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk()->assertJsonPath('data.refund_eligibility', 'PARTIAL');
    $refund = (string) DB::table('refunds')->where('payment_id', $case['payment'])->value('id'); // 10% of 65,000 = 6,500
    $doctorId = $this->doctor->id;

    // Four days on, with the refund still open: nothing is payable, not even the part that stays with the doctor.
    $this->travelTo(CarbonImmutable::now()->addDays(4));
    [$maker, $checker] = finance_pair();
    expect(withdrawable($maker, $doctorId))->toBe(0);

    decide($maker, $refund)->assertOk();
    app(SystemRefunds::class)->send($refund);
    app(ReconcilePayments::class)->handle();
    expect(refund_row($refund)->status)->toBe('SUCCEEDED');
    // 58,500 after the 10% commission, plus the 650 commission returned, less the 6,500 refunded.
    expect(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(52650);

    // The hold counts from the cancellation (four days ago), not from the refund: the remainder is payable now, as kept money.
    [$maker, $checker] = finance_pair();
    expect(po_read("admin/doctors/{$doctorId}/payout-account", $maker)->json('data.withdrawable'))->toBe(['amount' => 52650, 'currency' => 'PHP', 'completed' => 0, 'kept' => 52650]);

    pay_out_all($maker, $checker, $doctorId, 52650, 'BDO-KEPT-0001');
    expect(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(0)->and(withdrawable($maker, $doctorId))->toBe(0)->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('pays the whole amount of a rejected cancellation refund exactly 72 hours after the cancellation, and not a second before (real path)', function () {
    set_platform_rate(0);
    $case = paid_then_cancelled($this->headers, $this->slots[0], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');
    expect(refund_row($case['refund'])->status)->toBe('REQUESTED');
    $cancelledAt = CarbonImmutable::now();
    [, $staff] = admin_session(Role::FinanceOfficer);
    decide($staff, $case['refund'], 'reject')->assertOk()->assertJsonPath('data.status', 'REJECTED');
    $doctorId = $this->doctor->id;

    // Signing in moves the clock (a step-up waits 31 s), so both Finance sessions are made a minute and a half early, then the clock is set exactly.
    $this->travelTo($cancelledAt->addDays(3)->subSeconds(90));
    [$maker, $checker] = finance_pair();
    $this->travelTo($cancelledAt->addDays(3)->subSecond()); // the hold counts from the cancellation, not from the rejection
    expect(withdrawable($maker, $doctorId))->toBe(0);
    $this->travelTo($cancelledAt->addDays(3)); // exactly 72 hours: payable (inclusive)
    expect(po_read("admin/doctors/{$doctorId}/payout-account", $maker)->json('data.withdrawable'))->toBe(['amount' => 65000, 'currency' => 'PHP', 'completed' => 0, 'kept' => 65000]);
    config(['payouts.account_change_hold_hours' => 0]);
    pay_out_all($maker, $checker, $doctorId, 65000, 'BDO-REJECTED-0001');
    expect(withdrawable($maker, $doctorId))->toBe(0)->and(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(0)->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('never pays the doctor while a cancellation refund the gateway refused stays FAILED, however long it has been (real path)', function () {
    $case = paid_then_cancelled($this->headers, $this->slots[0], $this->managerHeaders, 'DOCTOR_UNAVAILABLE');
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');
    [, $staff] = admin_session(Role::FinanceOfficer);
    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'FAILED');

    $this->travelTo(CarbonImmutable::now()->addDays(30));
    [$maker] = finance_pair();
    expect(withdrawable($maker, $this->doctor->id))->toBe(0)
        ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(65000); // the doctor's share is still held, not released and not payable
});

it('pays a late cancellation and a no-show after their own holds, each counted once', function () {
    config(['payouts.account_change_hold_hours' => 0]);
    set_platform_rate(1000);
    $late = pay_booking($this->headers, $this->slots[0]);
    gateway_says(pay($this->headers, $late['appointment'])->json('data.id'), PaymentStatus::Paid, 'evt_late')->assertOk();
    $missed = pay_booking($this->headers, $this->slots[1]);
    gateway_says(pay($this->headers, $missed['appointment'])->json('data.id'), PaymentStatus::Paid, 'evt_missed')->assertOk();
    $doctorId = $this->doctor->id;

    // After the free-cancel cutoff the patient's cancel gives no refund: the doctor keeps the money.
    $this->travelTo(CarbonImmutable::parse('2027-03-07 12:00', 'Asia/Manila'));
    cancel_it(session_for($this->patient), $late['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');
    // The second one starts at 09:25 on the 8th; the clinic records the no-show after the grace period.
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:30', 'Asia/Manila'));
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$missed['appointment']}/no-show", [], [...session_for($this->doctor->user->refresh()), 'Idempotency-Key' => (string) Str::uuid7()])->assertOk()->assertJsonPath('data.status', 'NO_SHOW');
    expect(DB::table('refunds')->count())->toBe(0);

    // 2027-03-09: neither hold has passed.
    $this->travelTo(CarbonImmutable::parse('2027-03-09 12:00', 'Asia/Manila'));
    [$maker, $checker] = finance_pair();
    expect(withdrawable($maker, $doctorId))->toBe(0);

    // 2027-03-10 13:00: three days after the cancellation (12:00 on the 7th), but not yet after the no-show (10:30 on the 8th).
    $this->travelTo(CarbonImmutable::parse('2027-03-10 13:00', 'Asia/Manila'));
    [$maker, $checker] = finance_pair();
    expect(po_read("admin/doctors/{$doctorId}/payout-account", $maker)->json('data.withdrawable'))->toBe(['amount' => 58500, 'currency' => 'PHP', 'completed' => 0, 'kept' => 58500]);

    // 2027-03-11 11:00: both are past their hold.
    $this->travelTo(CarbonImmutable::parse('2027-03-11 11:00', 'Asia/Manila'));
    [$maker, $checker] = finance_pair();
    expect(withdrawable($maker, $doctorId))->toBe(117000)->and(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(117000);

    pay_out_all($maker, $checker, $doctorId, 100000, 'BDO-KEPT-0002'); // draws from the sum: the rest cannot be drawn twice
    expect(withdrawable($maker, $doctorId))->toBe(17000)->and(account_balance('DOCTOR_PAYABLE', $doctorId))->toBe(17000);
    po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $doctorId, 'amount' => 50000])->assertStatus(422)->assertJsonPath('reason_code', 'exceeds_withdrawable');
    expect(ledger_balances()['TOTAL'])->toBe(0);
});

/** A booking paid, completed on the real path and with a DRAFT payout of the doctor's money; returns the payment, appointment, payout and Finance sessions. */
function paid_out_booking(object $test, int $slot = 0, int $payoutAmount = 60000): array
{
    config(['payouts.account_change_hold_hours' => 0]);
    $booking = pay_booking($test->headers, $test->slots[$slot]);
    $payment = pay($test->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_'.$payment)->assertOk();
    $completedAt = visit_completed($test, $booking['appointment'], $slot === 0 ? '2027-03-08 09:10' : '2027-03-08 09:35');
    $test->travelTo($completedAt->addDays(4));
    [, $maker] = admin_session(Role::FinanceOfficer);
    [, $checker] = admin_session(Role::FinanceOfficer);
    set_account($maker, $test->doctor->id)->assertOk();
    verify_account($checker, $test->doctor->id)->assertOk();
    $payout = po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $test->doctor->id, 'amount' => $payoutAmount])->assertCreated()->json('data.id');

    return ['appointment' => $booking['appointment'], 'payment' => $payment, 'payout' => $payout, 'maker' => $maker];
}

function requested_refund(string $paymentId, string $requestedBy): string
{
    $id = (string) Str::uuid7();
    DB::table('refunds')->insert(['id' => $id, 'payment_id' => $paymentId, 'amount' => 1000, 'currency' => 'PHP', 'reason_code' => 'PATIENT_CANCELLATION', 'status' => 'REQUESTED',
        'requested_by' => $requestedBy, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

it('refuses to approve a refund once the doctor may already be inside a payout; a cancelled payout lifts it', function () {
    $paid = paid_out_booking($this);
    $refund = requested_refund($paid['payment'], $this->patient->id);
    [, $finance] = admin_session(Role::FinanceOfficer);

    decide($finance, $refund)->assertStatus(409)->assertJsonPath('reason_code', 'doctor_already_paid');
    expect(refund_row($refund)->status)->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([]);

    po('POST', "admin/payouts/{$paid['payout']}/cancel", $paid['maker'], ['reason' => 'Cancelled for the test', 'expected_status' => 'DRAFT'])->assertOk();
    decide($finance, $refund)->assertOk();
    expect(refund_row($refund)->approved_by)->not->toBeNull(); // approved (the sync queue then sends it)
});

it('does not open a cancellation refund request when the doctor may already be paid', function () {
    $paid = paid_out_booking($this);

    app(CancellationRefunds::class)->request($paid['appointment'], RefundEligibility::Full, true, $this->patient->id, null);

    expect(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'refunds.not_requested')->count())->toBe(1);
});

/*
 * HAG-89: POST /appointments/{id}/complete. The treating doctor, or clinic staff of the appointment's location, marks a checked-in visit
 * completed, once. That row starts the doctor's payout hold. Every case below books and pays through the real HTTP paths.
 */

/** @return array{appointment: string, payment: string} a paid, CONFIRMED booking of this patient on slot $slot; the clock does not move */
function confirmed_paid(object $test, int $slot = 0): array
{
    $booking = pay_booking($test->headers, $test->slots[$slot]);
    $payment = pay($test->headers, $booking['appointment'])->assertCreated()->json('data.id');
    gateway_says($payment, PaymentStatus::Paid, 'evt_'.$payment)->assertOk();

    return ['appointment' => $booking['appointment'], 'payment' => $payment];
}

/** @return array{appointment: string, payment: string} a paid booking, on its day, checked in by the doctor */
function checked_in_paid(object $test, int $slot = 0): array
{
    $case = confirmed_paid($test, $slot);
    $test->travelTo(CarbonImmutable::parse('2027-03-08 09:10', 'Asia/Manila'));
    appt_act(doctor_session($test), $case['appointment'], 'check-in')->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');

    return $case;
}

function history_count(string $appointmentId): int
{
    return DB::table('appointment_status_history')->where('appointment_id', $appointmentId)->count();
}

it('completes a checked-in visit once, and records who, when and what the patient is told', function () {
    $case = checked_in_paid($this);
    $doctorUser = $this->doctor->user->refresh();
    $doctor = doctor_session($this);
    $before = history_count($case['appointment']);
    $key = (string) Str::uuid7();

    appt_act($doctor, $case['appointment'], 'complete', [], $key)->assertOk()->assertJsonPath('data.status', 'COMPLETED');

    $row = DB::table('appointment_status_history')->where('appointment_id', $case['appointment'])->where('to_status', 'COMPLETED')->sole();
    expect(history_count($case['appointment']))->toBe($before + 1)
        ->and([$row->from_status, $row->actor_type, $row->actor_id])->toBe(['CHECKED_IN', 'DOCTOR', $doctorUser->id])
        ->and(DB::table('audit_logs')->where('action', 'appointments.status_changed')->where('subject_id', $case['appointment'])->where('actor_user_id', $doctorUser->id)->count())->toBe(2) // check-in and complete
        ->and(DB::table('appointments')->where('id', $case['appointment'])->value('status'))->toBe('COMPLETED');

    // The patient is told in generic words only: no money, no clinical content, no names. The doctor is not told about their own action.
    $notice = DB::table('notifications')->where('type', 'appointments.completed')->sole();
    $data = json_decode((string) $notice->data, true);
    expect($notice->notifiable_id)->toBe($this->patient->id)
        ->and($data['title'])->toBe('Visit completed')->and($data['body'])->toBe('Your visit was marked completed.')
        ->and(json_encode($data))->not->toContain('65000')->and(json_encode($data))->not->toContain('PHP');

    // The same key again replays the stored answer and writes nothing.
    appt_act($doctor, $case['appointment'], 'complete', [], $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    expect(history_count($case['appointment']))->toBe($before + 1)->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(1);
});

it('lets clinic staff of the appointment\'s location complete it, and shows the action only to those who may take it', function () {
    $case = checked_in_paid($this);
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);
    $doctor = doctor_session($this);

    expect(pay_read($doctor, "appointments/{$case['appointment']}")->json('data.allowed_actions'))->toContain('complete')
        ->and(pay_read($staff, "appointments/{$case['appointment']}")->json('data.allowed_actions'))->toContain('complete')
        ->and(pay_read(session_for($this->patient), "appointments/{$case['appointment']}")->json('data.allowed_actions'))->not->toContain('complete');

    appt_act($staff, $case['appointment'], 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    expect(DB::table('appointment_status_history')->where('appointment_id', $case['appointment'])->where('to_status', 'COMPLETED')->value('actor_type'))->toBe('STAFF')
        ->and(pay_read($doctor, "appointments/{$case['appointment']}")->json('data.allowed_actions'))->not->toContain('complete');
});

it('refuses everyone without standing: 403 without the permission or without access to this appointment\'s record, 404 with no standing at all', function () {
    $elsewhere = add_location($this->clinicId, $this->managerHeaders);
    $case = checked_in_paid($this);
    $id = $case['appointment'];
    [$otherClinic] = clinic_with_manager('Reyes Clinic');
    app('auth')->forgetGuards();
    [, $otherDoctor] = verified_doctor('7654321', 'ACTIVE');

    $forbidden = [
        'the patient' => session_for($this->patient),
        'a stranger patient' => session_for(patient_account()),
        'an admin (no standing at appointments)' => admin_session(Role::Admin)[1],
        'finance' => admin_session(Role::FinanceOfficer)[1],
        'support' => admin_session(Role::SupportAgent)[1],
    ];
    foreach ($forbidden as $who => $headers) {
        appt_act($headers, $id, 'complete')->assertForbidden();
    }
    $hidden = [
        'staff of another location of the clinic' => clinic_member($this->clinicId, Role::ClinicStaff, $elsewhere)[1],
        'a manager of another clinic' => clinic_member($otherClinic, Role::ClinicManager)[1],
        'another doctor' => $otherDoctor,
        'a super admin (holds the permission, has no standing)' => admin_session(Role::SuperAdmin)[1],
    ];
    foreach ($hidden as $who => $headers) {
        appt_act($headers, $id, 'complete')->assertNotFound();
    }
    // A doctor whose assignment here has ended can see the appointment but no longer runs its front desk.
    DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => '2027-03-08']);
    appt_act(doctor_session($this), $id, 'complete')->assertForbidden();

    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CHECKED_IN')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'COMPLETED')->count())->toBe(0)
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(0);
});

it('refuses a status that cannot be completed with 409 and the status it has now, and changes nothing', function (string $status) {
    $case = checked_in_paid($this);
    $id = $case['appointment'];
    // FIXTURE: a status no completion path leads from. CHECKED_IN is the real one; the others are set to prove the refusal.
    DB::table('appointments')->where('id', $id)->update(['status' => $status]);
    $before = history_count($id);

    appt_act(doctor_session($this), $id, 'complete')->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')
        ->assertJsonPath('reason_code', 'not_completable')->assertJsonPath('errors.current_status.0', $status);

    expect(history_count($id))->toBe($before)->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe($status)
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(0);
})->with(['not checked in' => ['CONFIRMED'], 'cancelled' => ['CANCELLED'], 'no-show' => ['NO_SHOW'], 'expired' => ['EXPIRED'], 'awaiting payment' => ['PENDING_PAYMENT']]);

it('refuses completion before the booked start with 409 too_early and hides the action until then; from the start it completes (B-M1)', function () {
    $case = confirmed_paid($this);
    $id = $case['appointment'];
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:30', 'Asia/Manila')); // the same day, before the 09:00 start
    $doctor = doctor_session($this);
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);
    appt_act($doctor, $id, 'check-in')->assertOk();

    foreach (['the doctor' => $doctor, 'clinic staff' => $staff] as $who => $headers) {
        appt_act($headers, $id, 'complete')->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'too_early');
        expect(pay_read($headers, "appointments/{$id}")->json('data.allowed_actions'))->not->toContain('complete');
    }
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:59:59', 'Asia/Manila'));
    $doctor = doctor_session($this); // a fresh session: the one from 08:30 has expired
    appt_act($doctor, $id, 'complete')->assertStatus(409)->assertJsonPath('reason_code', 'too_early');
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CHECKED_IN')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'COMPLETED')->count())->toBe(0)
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-03-08 09:00', 'Asia/Manila'));
    expect(pay_read($doctor, "appointments/{$id}")->json('data.allowed_actions'))->toContain('complete');
    appt_act($doctor, $id, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
});

/** FIXTURE: booking is in-person only so far, so the paid booking and its service are turned into ONLINE ones (no location). */
function made_online(string $appointmentId): void
{
    $modeId = DB::table('appointments')->where('id', $appointmentId)->value('doctor_service_mode_id');
    DB::table('doctor_services')->where('id', DB::table('doctor_service_modes')->where('id', $modeId)->value('doctor_service_id'))->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
    DB::table('doctor_service_modes')->where('id', $modeId)->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
    DB::table('doctor_schedule_shifts')->where('doctor_service_mode_id', $modeId)->update(['clinic_location_id' => null]);
    DB::table('appointments')->where('id', $appointmentId)->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
}

it('lets the doctor of an ONLINE appointment check it in and complete it; no clinic party exists for it (B-L1)', function () {
    $case = confirmed_paid($this);
    $id = $case['appointment'];
    made_online($id);
    // An online visit is not tied to a clinic: an ended clinic assignment does not take it away.
    DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => '2027-03-08']);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 09:10', 'Asia/Manila'));
    $doctor = doctor_session($this);
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);

    expect(pay_read($doctor, "appointments/{$id}")->json('data.allowed_actions'))->toContain('check_in');
    appt_act($staff, $id, 'check-in')->assertNotFound();
    appt_act($doctor, $id, 'check-in')->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');
    expect(pay_read($doctor, "appointments/{$id}")->json('data.allowed_actions'))->toContain('complete');
    appt_act($staff, $id, 'complete')->assertNotFound();
    app('auth')->forgetGuards();
    appt_act(session_for($this->patient), $id, 'complete')->assertForbidden();

    appt_act($doctor, $id, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    expect(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'COMPLETED')->value('actor_type'))->toBe('DOCTOR');
});

it('completes an IN_PROGRESS appointment too, but refuses a second complete with a new key and leaves one row', function () {
    $case = checked_in_paid($this);
    $id = $case['appointment'];
    DB::table('appointments')->where('id', $id)->update(['status' => 'IN_PROGRESS']); // FIXTURE: nothing starts an appointment consultation yet
    $doctor = doctor_session($this);

    appt_act($doctor, $id, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    appt_act($doctor, $id, 'complete')->assertStatus(409)->assertJsonPath('reason_code', 'not_completable')->assertJsonPath('errors.current_status.0', 'COMPLETED');

    expect(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'COMPLETED')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(1);
});

it('acts on expected_status only when the appointment still has it, judged on the locked row', function () {
    $case = checked_in_paid($this);
    $id = $case['appointment'];
    $doctor = doctor_session($this);

    appt_act($doctor, $id, 'complete', ['expected_status' => 'CONFIRMED'])->assertStatus(409)->assertJsonPath('reason_code', 'appointment_status_changed')
        ->assertJsonPath('errors.current_status.0', 'CHECKED_IN');
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CHECKED_IN');
    appt_act($doctor, $id, 'complete', ['expected_status' => 'NOT_A_STATUS'])->assertStatus(422);

    appt_act($doctor, $id, 'complete', ['expected_status' => 'CHECKED_IN'])->assertOk()->assertJsonPath('data.status', 'COMPLETED');
});

it('starts no payout hold for money that is not completed, and clears the flag and the rescheduling task of a completed appointment', function () {
    $case = checked_in_paid($this);
    $id = $case['appointment'];
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    DB::table('rescheduling_tasks')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $id, 'reason' => 'SCHEDULE_CHANGE', 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
    set_platform_rate(0);
    [, $finance] = admin_session(Role::FinanceOfficer);
    expect(withdrawable($finance, $this->doctor->id))->toBe(0); // checked in is not completed

    appt_act(doctor_session($this), $id, 'complete')->assertOk()->assertJsonPath('data.needs_rescheduling', false);

    expect(DB::table('rescheduling_tasks')->where('appointment_id', $id)->value('status'))->toBe('RESOLVED');
});

it('keeps the ledger untouched by a completion: no posting, no refund, no payment change', function () {
    $case = checked_in_paid($this);
    $before = [DB::table('financial_ledger')->count(), DB::table('payment_transactions')->count(), DB::table('refunds')->count(), DB::table('payments')->where('id', $case['payment'])->value('status')];

    appt_act(doctor_session($this), $case['appointment'], 'complete')->assertOk();

    expect([DB::table('financial_ledger')->count(), DB::table('payment_transactions')->count(), DB::table('refunds')->count(), DB::table('payments')->where('id', $case['payment'])->value('status')])->toBe($before)
        ->and(ledger_balances()['TOTAL'])->toBe(0);
});

/*
 * The refund-after-payout guard (HAG-89 precondition, review p6fixes M-1). Every refund path asks the same rule under the doctor's row lock:
 * a refund is not opened, approved or sent when the doctor's share may already be inside a payout. Refund rows that no HTTP path creates
 * (an ADMIN refund, a refund on a COMPLETED booking) are written by the tests and say so.
 */

/** FIXTURE: a refund row of a kind no code path creates yet (ADMIN), approved by a person, ready to send. */
function approved_admin_refund(string $paymentId, int $amount = 1000, string $reason = 'ADMIN'): string
{
    $id = (string) Str::uuid7();
    $payer = (string) DB::table('payments')->where('id', $paymentId)->value('payer_user_id');
    $staff = (string) DB::table('users')->where('id', '<>', $payer)->value('id');
    DB::table('refunds')->insert(['id' => $id, 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'PHP', 'reason_code' => $reason, 'status' => 'APPROVED',
        'requested_by' => $payer, 'approved_by' => $staff, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

it('records a refused approval: the refund stays REQUESTED, is put on the reconciliation list and the refusal is audited; approving later clears it', function () {
    $paid = paid_out_booking($this);
    $refund = requested_refund($paid['payment'], $this->patient->id);
    [, $finance] = admin_session(Role::FinanceOfficer);

    decide($finance, $refund)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'doctor_already_paid');

    expect(refund_row($refund)->status)->toBe('REQUESTED')->and(refund_row($refund)->needs_review_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'refunds.blocked')->where('subject_id', $refund)->count())->toBe(1)
        ->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([]);

    po('POST', "admin/payouts/{$paid['payout']}/cancel", $paid['maker'], ['reason' => 'Cancelled for the test', 'expected_status' => 'DRAFT'])->assertOk();
    decide($finance, $refund)->assertOk();
    expect(refund_row($refund)->needs_review_at)->toBeNull();
});

it('does not send an approved refund of any kind once the doctor may be paid: it stays APPROVED, flagged and audited, and goes out after the payout is cancelled', function (string $reason) {
    $paid = paid_out_booking($this);
    $refund = approved_admin_refund($paid['payment'], 1000, $reason);

    app(SystemRefunds::class)->send($refund);

    expect(refund_row($refund)->status)->toBe('APPROVED')->and(refund_row($refund)->needs_review_at)->not->toBeNull()
        ->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->where('subject_id', $refund)->count())->toBe(1);
    app(SystemRefunds::class)->send($refund); // a repeat is a no-op, not a second flag
    expect(DB::table('audit_logs')->where('action', 'refunds.needs_review')->where('subject_id', $refund)->count())->toBe(1);

    po('POST', "admin/payouts/{$paid['payout']}/cancel", $paid['maker'], ['reason' => 'Cancelled for the test', 'expected_status' => 'DRAFT'])->assertOk();
    fake_gateway()->settleRefunds(provider_id($paid['payment']), 'SUCCEEDED');
    app(SystemRefunds::class)->send($refund);
    expect(refund_row($refund)->status)->toBe('SUCCEEDED')->and(refund_row($refund)->needs_review_at)->toBeNull()->and(ledger_balances()['TOTAL'])->toBe(0);
})->with(['an ADMIN refund' => ['ADMIN'], 'a SERVICE_ISSUE refund' => ['SERVICE_ISSUE'], 'a cancellation refund' => ['PATIENT_CANCELLATION']]);

it('reconciliation re-sends a refund held back at send once the blocking payout is cancelled, and never while it still blocks (B-L2)', function () {
    $paid = paid_out_booking($this);
    $refund = approved_admin_refund($paid['payment'], 1000, 'SERVICE_ISSUE');
    app(SystemRefunds::class)->send($refund);
    expect(refund_row($refund)->needs_review_at)->not->toBeNull();

    app()->call([new ReconcilePayments, 'handle']); // still blocked: retried, refused again, flagged once, nothing sent
    expect(refund_row($refund)->status)->toBe('APPROVED')->and(refund_row($refund)->needs_review_at)->not->toBeNull()
        ->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([])
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->where('subject_id', $refund)->count())->toBe(1);

    po('POST', "admin/payouts/{$paid['payout']}/cancel", $paid['maker'], ['reason' => 'Cancelled for the test', 'expected_status' => 'DRAFT'])->assertOk();
    fake_gateway()->settleRefunds(provider_id($paid['payment']), 'SUCCEEDED');
    app()->call([new ReconcilePayments, 'handle']);

    expect(refund_row($refund)->status)->toBe('SUCCEEDED')->and(refund_row($refund)->needs_review_at)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'refunds.unblocked')->where('subject_id', $refund)->whereNull('actor_user_id')->count())->toBe(1)
        ->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('reconciliation does not re-send a flagged refund that is not APPROVED (a refused approval stays with a person)', function () {
    $paid = paid_out_booking($this);
    $refund = requested_refund($paid['payment'], $this->patient->id);
    [, $finance] = admin_session(Role::FinanceOfficer);
    decide($finance, $refund)->assertStatus(409);

    Queue::fake([ProcessRefund::class]);
    $this->travel(1)->hours();
    app()->call([new ReconcilePayments, 'handle']);
    Queue::assertNotPushed(ProcessRefund::class);
});

it('still refunds a completed appointment before any payout exists, and holds the doctor\'s money back while the refund is open', function () {
    set_platform_rate(0);
    $case = confirmed_paid($this);
    $completedAt = visit_completed($this, $case['appointment']);
    $refund = requested_refund($case['payment'], $this->patient->id);
    DB::table('refunds')->where('id', $refund)->update(['amount' => 65000]);
    $this->travelTo($completedAt->addDays(4));
    [$maker, $checker] = finance_pair();
    expect(withdrawable($maker, $this->doctor->id))->toBe(0); // an open refund holds the whole payment back

    fake_gateway()->settleRefunds(provider_id($case['payment']), 'SUCCEEDED');
    decide($maker, $refund)->assertOk();

    expect(refund_row($refund)->status)->toBe('SUCCEEDED')->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(0)->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('does not block a refund opened before a payout that could not contain its money (the payout was made on other money)', function () {
    set_platform_rate(0);
    $a = confirmed_paid($this, 0);
    $b = confirmed_paid($this, 1);
    $completedA = visit_completed($this, $a['appointment'], '2027-03-08 09:10');
    visit_completed($this, $b['appointment'], '2027-03-08 09:35');
    $refund = requested_refund($b['payment'], $this->patient->id); // B's refund is open from now on
    DB::table('refunds')->where('id', $refund)->update(['amount' => 65000]);
    $this->travelTo($completedA->addDays(4));
    [$maker, $checker] = finance_pair();
    config(['payouts.account_change_hold_hours' => 0]);
    set_account($maker, $this->doctor->id)->assertOk();
    verify_account($checker, $this->doctor->id)->assertOk();
    // Only A's money is withdrawable: B's payment has an open refund.
    expect(withdrawable($maker, $this->doctor->id))->toBe(65000);
    po('POST', 'admin/payouts', $maker, ['doctor_profile_id' => $this->doctor->id, 'amount' => 65000])->assertCreated();

    fake_gateway()->settleRefunds(provider_id($b['payment']), 'SUCCEEDED');
    decide($maker, $refund)->assertOk(); // the payout was created after the refund was opened, so it cannot hold B's money

    expect(refund_row($refund)->status)->toBe('SUCCEEDED')->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBe(0)
        ->and(account_balance('PAYOUT_CLEARING', $this->doctor->id))->toBe(65000)->and(ledger_balances()['TOTAL'])->toBe(0);
});

it('makes a refund that would take more than the doctor\'s payable balance loud when the gateway has already paid it', function () {
    $paid = paid_out_booking($this); // the doctor's payable is mostly reserved in a DRAFT payout
    $refund = requested_refund($paid['payment'], $this->patient->id);
    // FIXTURE: a refund already in flight at the gateway (PROCESSING) for the whole payment, as if it had been approved before the payout existed.
    DB::table('refunds')->where('id', $refund)->update(['amount' => 65000, 'status' => 'PROCESSING', 'approved_by' => (string) DB::table('users')->where('id', '<>', $this->patient->id)->value('id'), 'approved_at' => now()]);
    fake_gateway()->settleRefunds(provider_id($paid['payment']), 'SUCCEEDED');

    app(SystemRefunds::class)->send($refund); // the money may already have moved, so it is posted, never refused, and a person is told

    expect(refund_row($refund)->status)->toBe('SUCCEEDED')->and(refund_row($refund)->needs_review_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->where('subject_id', $refund)->count())->toBe(1)
        ->and(account_balance('DOCTOR_PAYABLE', $this->doctor->id))->toBeLessThan(0);
});

/* D-05 gaps 1, 2, 4 and 10, on the fake gateway. */

function cancel_payment(array $headers, string $paymentId, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/payments/{$paymentId}/cancel", [], [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

/** @return array{appointment: string, payment: string} an unpaid booking with an open GCash payment */
function open_payment(array $headers, string $slotId): array
{
    $appointment = pay_booking($headers, $slotId)['appointment'];

    return ['appointment' => $appointment, 'payment' => pay($headers, $appointment)->assertCreated()->json('data.id')];
}

it('returns the payer to the fixed address of their client, never to one a request names', function () {
    config(['payments.return_urls' => ['APP' => 'mediconnect://payments/return', 'WEB' => 'https://web.example.test/payments/return']]);
    $booking = pay_booking($this->headers, $this->slots[0]);
    $id = pay($this->headers, $booking['appointment'], ['client' => 'APP', 'return_url' => 'https://evil.example.test'])->assertCreated()->json('data.id');
    expect(fake_gateway()->returnUrlOf(provider_id($id)))->toBe('mediconnect://payments/return');

    $web = open_payment($this->headers, $this->slots[1]);
    cancel_payment($this->headers, $web['payment'])->assertOk();
    $second = pay($this->headers, $web['appointment'], ['client' => 'WEB'])->assertCreated()->json('data.id');
    expect(fake_gateway()->returnUrlOf(provider_id($second)))->toBe('https://web.example.test/payments/return');

    pay($this->headers, $web['appointment'], ['client' => 'https://evil.example.test'])->assertStatus(422);
});

it('cancels an open payment only when the gateway confirms, then lets another method be used', function () {
    $case = open_payment($this->headers, $this->slots[0]);

    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.next_action', null);
    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    expect(fake_gateway()->verifyPayment(provider_id($case['payment']))->status)->toBe(PaymentStatus::Cancelled)
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('audit_logs')->where('action', 'payments.cancel_requested')->count())->toBe(1);
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated()->assertJsonPath('data.method', 'MAYA');
});

it('keeps a payment open when the gateway refuses to cancel it', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Authorized);

    cancel_payment($this->headers, $case['payment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_not_cancellable');

    expect(DB::table('payments')->value('status'))->toBe('AUTHORIZED');
});

it('settles instead of cancelling a payment that was already paid', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid);

    cancel_payment($this->headers, $case['payment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_already_paid');

    expect(DB::table('payments')->value('status'))->toBe('PAID')->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('refunds')->count())->toBe(0);
});

it('lets only the payer cancel a payment', function () {
    $case = open_payment($this->headers, $this->slots[0]);

    cancel_payment(signed_in(patient_account()), $case['payment'])->assertNotFound();
    cancel_payment($this->doctorHeaders, $case['payment'])->assertStatus(404);
    cancel_payment($this->managerHeaders, $case['payment'])->assertNotFound();
    fresh_session();
    $this->postJson("/api/v1/payments/{$case['payment']}/cancel")->assertUnauthorized();

    expect(DB::table('payments')->value('status'))->toBe('PENDING');
});

it('cancels the open payment when the unpaid booking is cancelled, and returns money that still arrives', function () {
    $case = open_payment($this->headers, $this->slots[0]);

    cancel_it($this->headers, $case['appointment'])->assertOk();
    expect(DB::table('payments')->value('status'))->toBe('CANCELLED');

    // The provider takes the money after all.
    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CANCELLED');
    returned_in_full($case['payment'], 'CAPTURE_ON_CANCELLED_BOOKING');
});

it('finds money paid on a cancelled payment when its webhook is lost', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $case['payment'])->assertOk();
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid);

    $this->travel(61)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    // The payer had cancelled it, so it goes back and the booking is not revived (D-10c).
    expect(DB::table('appointments')->value('status'))->not->toBe('CONFIRMED');
    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
});

it('confirms once and closes the other payment when a given-up payment is paid after all, and queues a second charge for Finance', function (bool $secondPaidToo) {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_says($case['payment'], PaymentStatus::Failed)->assertOk(); // given up without the payer cancelling it
    $second = pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated()->json('data.id');
    if ($secondPaidToo) {
        fake_gateway()->settle(provider_id($second), PaymentStatus::Paid);
    }

    gateway_says($case['payment'], PaymentStatus::Paid, 'evt_2')->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
    if (! $secondPaidToo) {
        expect(DB::table('payments')->where('id', $second)->value('status'))->toBe('CANCELLED')->and(DB::table('refunds')->count())->toBe(0);

        return;
    }
    expect(DB::table('payments')->where('id', $second)->value('status'))->toBe('PAID')
        ->and(DB::table('refunds')->get(['payment_id', 'reason_code', 'reason_note', 'status'])->all())
        ->toEqual([(object) ['payment_id' => $second, 'reason_code' => 'SERVICE_ISSUE', 'reason_note' => 'DUPLICATE_PAYMENT', 'status' => 'REQUESTED']])
        ->and(DB::table('notifications')->where('type', 'payments.under_review')->count())->toBeGreaterThan(0)
        ->and(fake_gateway()->refundsOf(provider_id($second)))->toBe([]);
})->with(['the newer one still unpaid' => false, 'both paid' => true]);

it('flags a wrong amount for Finance, tells the patient and refuses another charge', function (string $how) {
    $case = open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 100);
    $how === 'webhook' ? post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_1'))->assertOk()
        : cancel_payment($this->headers, $case['payment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');

    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.status', 'FAILED')->assertJsonPath('data.under_review', true)
        ->assertJsonPath('data.refund.status', 'REQUESTED');
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
    pay_read($this->headers, "appointments/{$case['appointment']}")->assertOk();
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $finance)->assertOk()->assertJsonPath('data.0.system_note', 'AMOUNT_MISMATCH')->assertJsonPath('data.0.amount.amount', 100)->assertJsonPath('data.0.can_decide', true);

    expect(DB::table('notifications')->where('type', 'payments.under_review')->count())->toBeGreaterThan(0)
        ->and(DB::table('payment_transactions')->count())->toBe(1);
})->with(['webhook', 'cancel']);

/* Review 6P-1: findings m-1, m-2, m-4, m-5, s-1. */

/** The provider reports this money as paid, and calls us. */
function gateway_took(string $paymentId, ?int $amount = null, ?string $currency = null, string $eventId = 'evt_took'): TestResponse
{
    fake_gateway()->settle(provider_id($paymentId), PaymentStatus::Paid, $amount, $currency);

    return post_webhook(...fake_gateway()->webhook(provider_id($paymentId), 'payment.paid', $eventId));
}

it('closes the other open payment and refuses to hand it out again when a late wrong amount arrives', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $case['payment'])->assertOk();
    $key = (string) Str::uuid7();
    $second = pay($this->headers, $case['appointment'], ['method' => 'MAYA'], $key)->assertCreated()->json('data.id');

    gateway_took($case['payment'], 100)->assertOk();

    expect(DB::table('payments')->where('id', $second)->value('status'))->toBe('CANCELLED');
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
    pay_read($this->headers, "appointments/{$case['appointment']}/payment")->assertOk()->assertJsonPath('data.id', $case['payment'])->assertJsonPath('data.under_review', true);
});

it('checks "under review" before handing out an open payment the provider would not close', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $case['payment'])->assertOk();
    $second = pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($second), PaymentStatus::Authorized);

    gateway_took($case['payment'], 100)->assertOk();

    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
});

it('gives Finance a zero entry, with no posting, for a paid answer without a usable amount or currency', function (int $amount, ?string $currency) {
    $case = open_payment($this->headers, $this->slots[0]);

    gateway_took($case['payment'], $amount, $currency)->assertOk();

    expect(DB::table('payments')->value('status'))->toBe('FAILED')->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('refunds')->get(['reason_note', 'status', 'amount', 'currency'])->all())
        ->toEqual([(object) ['reason_note' => 'AMOUNT_MISMATCH', 'status' => 'REQUESTED', 'amount' => 0, 'currency' => 'PHP']])
        ->and(DB::table('payment_transactions')->count())->toBe(0);
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $finance)->assertOk()->assertJsonPath('data.0.captured_amount.amount', 0)
        ->assertJsonPath('data.0.expected_amount.amount', 65000)->assertJsonPath('data.0.can_decide', false);
})->with(['zero' => [0, null], 'negative' => [-5, null], 'unreadable currency' => [65000, 'PESOS']]);

it('reads a lower-case currency as ours and confirms', function () {
    $case = open_payment($this->headers, $this->slots[0]);

    gateway_took($case['payment'], null, ' php ')->assertOk();

    expect(DB::table('payments')->value('status'))->toBe('PAID')->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
});

it('keeps a zero refund to the review entry, which can never be approved or sent', function (array $change) {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_took($case['payment'], 0)->assertOk();

    expect(fn () => DB::table('refunds')->update($change))->toThrow(QueryException::class, 'check constraint "refunds_');
})->with([[['status' => 'APPROVED']], [['reason_note' => null]]]);

it('shows Finance the money received and the money asked for, apart', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_took($case['payment'], 100)->assertOk();
    [, $finance] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/admin/refunds', $finance)->assertOk()->assertJsonPath('data.0.amount.amount', 100)
        ->assertJsonPath('data.0.captured_amount.amount', 100)->assertJsonPath('data.0.expected_amount.amount', 65000);
});

it('treats another currency of the same number, and more money than asked, as a mismatch', function (?int $amount, ?string $currency) {
    $case = open_payment($this->headers, $this->slots[0]);

    gateway_took($case['payment'], $amount, $currency)->assertOk();

    expect(DB::table('payments')->value('failure_code'))->toBe('AMOUNT_MISMATCH')->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('refunds')->value('status'))->toBe('REQUESTED');
})->with(['other currency' => [null, 'USD'], 'overpayment' => [70000, null]]);

it('stops asking about a closed payment once the late window has passed', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $case['payment'])->assertOk();
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid);

    $this->travel(26)->hours();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('payments')->value('status'))->toBe('CANCELLED');
});

it('leaves the payment of an expired booking open, so late money can still revive it', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    DB::table('appointments')->update(['status' => 'EXPIRED']);

    app(PaymentSettlement::class)->sync($case['payment'], ConfirmedVia::Reconciliation);

    expect(DB::table('payments')->value('status'))->toBe('PENDING')->and(fake_gateway()->verifyPayment(provider_id($case['payment']))->status)->toBe(PaymentStatus::Pending);
});

it('closes the payment through reconciliation when the job after a booking cancel is lost', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    $queue = app('queue');
    Queue::fake();
    cancel_it($this->headers, $case['appointment'])->assertOk();
    expect(DB::table('payments')->value('status'))->toBe('PENDING');

    Queue::swap($queue);
    $this->travel(11)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('payments')->value('status'))->toBe('CANCELLED');
});

it('lets a current guardian cancel the payment', function () {
    app('auth')->forgetGuards();
    $child = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $hold = $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->slots[0], 'patient_profile_id' => $child], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
    $appointment = $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $payment = pay($this->headers, $appointment)->assertCreated()->json('data.id');

    cancel_payment($this->headers, $payment)->assertOk()->assertJsonPath('data.status', 'CANCELLED');
});

it('leaves the payment open when the gateway call of a cancel fails, and cancels on the retry', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    $real = fake_gateway();
    $down = true;
    // One double for both calls: the router keeps the controller, so a second swap would not reach it.
    $flaky = Mockery::mock(PaymentGatewayInterface::class, ['key' => 'fake', 'assertAvailable' => null]);
    $flaky->shouldReceive('verifyPayment')->andReturnUsing(function (string $id) use ($real, &$down) {
        if ($down) {
            throw new RuntimeException('timeout');
        }

        return $real->verifyPayment($id);
    });
    $flaky->shouldReceive('cancelPayment')->andReturnUsing(fn (string $id) => $real->cancelPayment($id));
    app()->instance(PaymentGatewayInterface::class, $flaky);

    cancel_payment($this->headers, $case['payment'])->assertStatus(500);
    expect(DB::table('payments')->value('status'))->toBe('PENDING');

    $down = false;
    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
});

it('starts no payment outside local and testing until both return addresses are HTTPS', function (string $app, string $web, int $status) {
    $appointment = pay_booking($this->headers, $this->slots[0])['appointment'];
    // A provider that would take the money: only the addresses are in question.
    app()->instance(PaymentGatewayInterface::class, fake_gateway());
    config(['payments.return_urls' => ['APP' => $app, 'WEB' => $web]]);
    app()->detectEnvironment(fn () => 'production');

    pay($this->headers, $appointment)->assertStatus($status);

    expect(DB::table('payments')->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'local default' => ['mediconnect://payments/return', 'http://localhost:3000/payments/return', 503],
    'web missing' => ['https://app.example.test/return', '', 503],
    'app scheme' => ['mediconnect://payments/return', 'https://web.example.test/return', 503],
    'both https' => ['https://app.example.test/return', 'https://web.example.test/return', 201],
]);

it('hands out no payment link when money is set aside while the provider is answering (review 6P-2 n-6)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $flagged = false;
    // The gateway answer is stored in the attempt row, after the first "under review" check.
    DB::listen(function ($query) use (&$flagged) {
        if (! $flagged && str_contains($query->sql, 'payment_attempts')) {
            $flagged = true;
            DB::table('payments')->update(['failure_code' => Payment::AMOUNT_MISMATCH]);
        }
    });

    pay($this->headers, $booking['appointment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
    expect($flagged)->toBeTrue();
});

/* D-10c: money on a payment its payer cancelled goes back in full and never confirms a booking. */

/** The payer cancels; afterwards the provider reports the money as taken, found by the webhook or by reconciliation. */
function late_money(string $paymentId, string $how, string $eventId = 'evt_late'): void
{
    if ($how === 'webhook') {
        gateway_took($paymentId, eventId: $eventId)->assertOk();

        return;
    }
    fake_gateway()->settle(provider_id($paymentId), PaymentStatus::Paid);
    test()->travel(61)->minutes();
    app()->call([new ReconcilePayments, 'handle']);
}

it('returns money on a payment the payer cancelled, although the time is still free', function (string $how) {
    $case = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    late_money($case['payment'], $how);
    // Told again, and checked again.
    post_webhook(...fake_gateway()->webhook(provider_id($case['payment']), 'payment.paid', 'evt_again'))->assertOk();
    app(PaymentSettlement::class)->sync($case['payment'], ConfirmedVia::Reconciliation);
    $this->travel(61)->minutes();
    app()->call([new ReconcilePayments, 'handle']);

    expect(DB::table('appointments')->value('status'))->not->toBe('CONFIRMED');
    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
    expect((string) DB::table('notifications')->where('type', 'payments.refund_started')->value('data'))->toContain('you had cancelled');
})->with(['webhook', 'reconciliation']);

it('leaves one confirmed booking and one refund when the payer cancels, books and pays another time, and the old money arrives', function () {
    $first = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $first['payment'])->assertOk();
    lose_hold();
    $this->headers = session_for($this->patient); // the clock moved past the access token
    $second = open_payment($this->headers, $this->slots[1]);
    gateway_says($second['payment'], PaymentStatus::Paid)->assertOk();

    late_money($first['payment'], 'webhook');

    expect(DB::table('appointments')->where('status', 'CONFIRMED')->pluck('id')->all())->toBe([$second['appointment']])
        ->and(DB::table('refunds')->get(['payment_id', 'reason_code', 'status', 'amount'])->all())
        ->toEqual([(object) ['payment_id' => $first['payment'], 'reason_code' => 'PAYMENT_CANCELLED_BY_PAYER', 'status' => 'SUCCEEDED', 'amount' => 65000]])
        ->and(fake_gateway()->refundsOf(provider_id($second['payment'])))->toBe([]);
});

it('still confirms when the provider refused the cancel, because the payer had not given the payment up', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Authorized);
    cancel_payment($this->headers, $case['payment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_not_cancellable');

    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('payments')->value('payer_cancel_requested_at'))->toBeNull();
});

it('remembers the cancel when the provider closed the page but the answer was never applied', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    DB::table('payments')->update(['payer_cancel_requested_at' => now()]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Cancelled);
    app(PaymentSettlement::class)->sync($case['payment'], ConfirmedVia::Reconciliation);

    late_money($case['payment'], 'webhook');

    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
});

it('leaves a wrong amount or a second charge on a cancelled payment with Finance', function (string $case) {
    $first = open_payment($this->headers, $this->slots[0]);
    cancel_payment($this->headers, $first['payment'])->assertOk();
    if ($case === 'second charge') {
        $second = pay($this->headers, $first['appointment'])->assertCreated()->json('data.id');
        gateway_says($second, PaymentStatus::Paid)->assertOk();
    }

    gateway_took($first['payment'], $case === 'wrong amount' ? 100 : null)->assertOk();

    expect(DB::table('refunds')->get(['reason_code', 'reason_note', 'status'])->all())
        ->toEqual([(object) ['reason_code' => 'SERVICE_ISSUE', 'reason_note' => $case === 'wrong amount' ? 'AMOUNT_MISMATCH' : 'DUPLICATE_PAYMENT', 'status' => 'REQUESTED']])
        ->and(fake_gateway()->refundsOf(provider_id($first['payment'])))->toBe([]);
})->with(['wrong amount', 'second charge']);

/* D-10d: Finance approves, and everything received goes back. */

/** @return array<string, int> what each account holds in each currency, debits less credits; accounts at zero left out */
function ledger_net(?string $paymentId = null): array
{
    return DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')
        ->when($paymentId !== null, fn ($q) => $q->where('t.payment_id', $paymentId))
        ->groupBy('l.account_type', 'l.currency')
        ->selectRaw("l.account_type || ' ' || l.currency AS account, sum(CASE WHEN l.direction = 'D' THEN l.amount ELSE -l.amount END)::bigint AS net")
        ->get()->filter(fn ($r) => $r->net != 0)->mapWithKeys(fn ($r) => [$r->account => (int) $r->net])->all();
}

/** @return array{appointment: string, payment: string, refund: string} a booking whose payment brought other money than asked */
function mismatched(array $headers, string $slotId, int $amount = 100, ?string $currency = null): array
{
    $case = open_payment($headers, $slotId);
    gateway_took($case['payment'], $amount, $currency)->assertOk();

    return [...$case, 'refund' => (string) DB::table('refunds')->value('id')];
}

it('returns everything received on a wrong amount once Finance approves, balances the books and lets the patient pay again', function (int $amount, ?string $currency) {
    $case = mismatched($this->headers, $this->slots[0], $amount, $currency);
    $received = ['amount' => $amount, 'currency' => $currency ?? 'PHP'];
    [, $staff] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $staff)->assertOk()->assertJsonPath('data.0.can_decide', true)
        ->assertJsonPath('data.0.captured_amount', $received)->assertJsonPath('data.0.expected_amount', ['amount' => 65000, 'currency' => 'PHP']);

    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'SUCCEEDED')->assertJsonPath('data.amount', $received);
    decide($staff, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'already_decided');
    app()->call([new ProcessRefund($case['refund']), 'handle']);

    expect(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([$amount])
        ->and(ledger_net())->toBe([])
        ->and(DB::table('payments')->first(['status', 'refunded_amount', 'paid_at']))->toEqual((object) ['status' => 'FAILED', 'refunded_amount' => 0, 'paid_at' => null])
        ->and(DB::table('audit_logs')->where('action', 'refunds.approved')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBeGreaterThan(0);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.under_review', false)->assertJsonPath('data.refund.status', 'SUCCEEDED');

    // The booking still stands: pay again, and that payment confirms it.
    $second = pay($this->headers, $case['appointment'])->assertCreated()->json('data.id');
    pay_read($this->headers, "appointments/{$case['appointment']}/payment")->assertOk()->assertJsonPath('data.id', $second);
    gateway_says($second, PaymentStatus::Paid, 'evt_second')->assertOk();
    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('refunds')->count())->toBe(1);

    [, $admin] = admin_session(Role::FinanceOfficer);
    app('auth')->forgetGuards();
    $today = CarbonImmutable::now('Asia/Manila')->toDateString();
    $money = $this->getJson("/api/v1/admin/reports?from={$today}&to={$today}", $admin)->assertOk()->json('data.money');
    expect($money['refunds'])->toHaveCount(1)->and($money['refunds'][0])->toMatchArray(['status' => 'SUCCEEDED', 'count' => 1, ...$received])
        ->and($money['captured'][0])->toMatchArray(['count' => 1, 'amount' => 65000, 'currency' => 'PHP']);
})->with(['too little' => [100, null], 'too much' => [90000, null], 'another currency' => [65000, 'USD']]);

it('has nothing to decide on a zero entry', function () {
    $case = mismatched($this->headers, $this->slots[0], 0);
    [, $staff] = admin_session(Role::FinanceOfficer);

    foreach (['approve', 'reject'] as $decision) {
        decide($staff, $case['refund'], $decision)->assertStatus(409)->assertJsonPath('reason_code', 'manual_only');
    }
    expect(refund_row($case['refund'])->status)->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
});

it('returns a second charge in full and leaves the first payment and the booking', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $first = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($first, PaymentStatus::Failed);
    $second = pay($this->headers, $booking['appointment'])->json('data.id');
    gateway_says($second, PaymentStatus::Paid, 'evt_2');
    gateway_says($first, PaymentStatus::Paid, 'evt_3')->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $refund)->assertOk()->assertJsonPath('data.status', 'SUCCEEDED')->assertJsonPath('data.amount.amount', 65000);

    expect(fake_gateway()->refundsOf(provider_id($first)))->toBe([65000])->and(fake_gateway()->refundsOf(provider_id($second)))->toBe([])
        ->and(ledger_net($first))->toBe([])
        ->and(DB::table('payments')->where('id', $first)->value('status'))->toBe('REFUNDED')
        ->and(DB::table('payments')->where('id', $second)->value('status'))->toBe('PAID')
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
});

it('keeps set-aside money queued and flagged when Finance rejects, because it may only be returned', function (string $kind) {
    $case = open_payment($this->headers, $this->slots[0]);
    if ($kind === 'second charge') {
        gateway_says($case['payment'], PaymentStatus::Failed);
        $second = pay($this->headers, $case['appointment'])->json('data.id');
        gateway_says($second, PaymentStatus::Paid, 'evt_2');
        gateway_says($case['payment'], PaymentStatus::Paid, 'evt_3');
    } else {
        gateway_took($case['payment'], 100);
    }
    $refund = (string) DB::table('refunds')->value('id');
    [, $staff] = admin_session(Role::FinanceOfficer);
    $notices = DB::table('notifications')->count();

    decide($staff, $refund, 'reject')->assertOk()->assertJsonPath('data.status', 'REQUESTED')->assertJsonPath('data.can_decide', true)
        ->assertJsonPath('data.decision_note', 'Checked the cancellation')->assertJsonPath('data.rejected_by', null);

    expect(refund_row($refund)->needs_review_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'refunds.rejection_recorded')->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe($notices)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
    decide($staff, $refund)->assertOk()->assertJsonPath('data.status', 'SUCCEEDED')->assertJsonPath('data.needs_review_at', null);
})->with(['wrong amount', 'second charge']);

it('keeps a wrong amount under review when the provider refuses the return', function () {
    $case = mismatched($this->headers, $this->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'FAILED');

    expect(refund_row($case['refund'])->needs_review_at)->not->toBeNull()
        ->and(ledger_net())->toEqual(['GATEWAY_CLEARING PHP' => 100, 'REFUND_PAYABLE PHP' => -100]);
    pay($this->headers, $case['appointment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
});

it('retries an approved wrong-amount return after the gateway does not answer, and returns it once', function () {
    $case = mismatched($this->headers, $this->slots[0], 90000);
    [, $staff] = admin_session(Role::FinanceOfficer);
    Queue::fake();
    decide($staff, $case['refund'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
    // Everything the books need is written before the provider is asked.
    expect(ledger_net())->toEqual(['GATEWAY_CLEARING PHP' => 90000, 'REFUND_PAYABLE PHP' => -90000]);
    $real = fake_gateway();
    $down = Mockery::mock(PaymentGatewayInterface::class);
    $down->shouldReceive('key')->andReturn('fake');
    $down->shouldReceive('refundStatus')->andThrow(new PaymentsUnavailable);
    app()->instance(PaymentGatewayInterface::class, $down);
    expect(fn () => app(SystemRefunds::class)->send($case['refund']))->toThrow(PaymentsUnavailable::class)
        ->and(refund_row($case['refund'])->status)->toBe('PROCESSING');

    app()->instance(PaymentGatewayInterface::class, $real);
    app(SystemRefunds::class)->send($case['refund']);
    app(SystemRefunds::class)->send($case['refund']);

    expect(refund_row($case['refund'])->status)->toBe('SUCCEEDED')->and($real->refundsOf(provider_id($case['payment'])))->toBe([90000])
        ->and(ledger_net())->toBe([]);
});

it('refuses to approve when what sits in suspense is not the amount of the refund', function () {
    $case = mismatched($this->headers, $this->slots[0]);
    DB::table('refunds')->update(['amount' => 101]);
    [, $staff] = admin_session(Role::FinanceOfficer);

    decide($staff, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_not_refundable');
    expect(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
});

it('lets only Finance with a fresh step-up, and never the payer, approve set-aside money', function () {
    $case = mismatched($this->headers, $this->slots[0]);
    decide($this->headers, $case['refund'])->assertForbidden();
    [, $stale] = admin_session(Role::FinanceOfficer, stepUp: false);
    decide($stale, $case['refund'])->assertUnauthorized(); // step-up required
    [$finance, $staff] = admin_session(Role::FinanceOfficer);
    DB::table('payments')->update(['payer_user_id' => $finance->id]);
    decide($staff, $case['refund'])->assertForbidden();

    expect(refund_row($case['refund'])->status)->toBe('REQUESTED')->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
});

/* GET /payments/latest (review 6W-8 m-2): what the return page reads. */

it('gives the payer the payment they started last, with the visit and its state, and nobody else\'s', function () {
    pay_read($this->headers, 'payments/latest')->assertNotFound();
    $old = open_payment($this->headers, $this->slots[0]);
    gateway_says($old['payment'], PaymentStatus::Paid)->assertOk();
    $this->travel(1)->seconds();
    $new = open_payment($this->headers, $this->slots[1]);
    $stranger = session_for(patient_account());

    pay_read($this->headers, 'payments/latest')->assertOk()->assertJsonPath('data.id', $new['payment'])
        ->assertJsonPath('data.payable_id', $new['appointment'])->assertJsonPath('data.appointment_status', 'PENDING_PAYMENT')->assertJsonPath('data.status', 'PENDING');
    pay_read($stranger, 'payments/latest')->assertNotFound();
    pay_read($this->doctorHeaders, 'payments/latest')->assertNotFound(); // no visit of their own
    pay_read($this->managerHeaders, 'payments/latest')->assertNotFound();

    // It asks the provider about an unfinished one, so a lost webhook does not keep the page waiting.
    fake_gateway()->settle(provider_id($new['payment']), PaymentStatus::Paid);
    $this->travel(11)->seconds();
    pay_read($this->headers, 'payments/latest')->assertOk()->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.appointment_status', 'CONFIRMED');
});

it('includes a dependant\'s payment in the latest one, only while the guardian is authorized', function () {
    app('auth')->forgetGuards();
    $child = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    $hold = $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->slots[0], 'patient_profile_id' => $child], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
    app('auth')->forgetGuards();
    $id = $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $payment = pay($this->headers, $id)->assertCreated()->json('data.id');

    pay_read($this->headers, 'payments/latest')->assertOk()->assertJsonPath('data.id', $payment);

    Dependent::query()->where('dependent_patient_profile_id', $child)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);
    pay_read($this->headers, 'payments/latest')->assertNotFound();
});

it('asks for a sign-in for the latest payment', function () {
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/payments/latest')->assertUnauthorized();
});

/* Review 6P-3 m-1 to m-6. */

/** A gateway whose cancel does what $cancel says (the real fake when null). Install before the first request of a route. */
function scripted_cancel(): object
{
    $gateway = new class(fake_gateway()) implements PaymentGatewayInterface
    {
        public ?Closure $cancel = null;

        public ?Closure $verify = null;

        public function __construct(public FakePaymentGateway $real) {}

        public function key(): string
        {
            return 'fake';
        }

        public function assertAvailable(): void {}

        public function createPayment(PaymentOrder $order): GatewayCheckout
        {
            return $this->real->createPayment($order);
        }

        public function verifyPayment(string $providerPaymentId): ?GatewayPayment
        {
            return $this->verify === null ? $this->real->verifyPayment($providerPaymentId) : ($this->verify)($providerPaymentId);
        }

        public function cancelPayment(string $providerPaymentId): ?GatewayPayment
        {
            return $this->cancel === null ? $this->real->cancelPayment($providerPaymentId) : ($this->cancel)($providerPaymentId);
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
    };
    app()->instance(PaymentGatewayInterface::class, $gateway);

    return $gateway;
}

/** Money arrives by webhook with the real fake back in place. */
function money_arrives(object $gateway, string $paymentId): void
{
    app()->instance(PaymentGatewayInterface::class, $gateway->real);
    gateway_took($paymentId, eventId: 'evt_after')->assertOk();
}

it('reads the open payment, not the returned one, and says whether a new one can be started', function () {
    $first = open_payment($this->headers, $this->slots[0]);
    $path = "appointments/{$first['appointment']}/payment";
    cancel_payment($this->headers, $first['payment'])->assertOk()->assertJsonPath('data.can_start_payment', true);
    $second = pay($this->headers, $first['appointment'], ['method' => 'MAYA'])->assertCreated()->assertJsonPath('data.can_start_payment', false)->json('data.id');

    gateway_took($first['payment'])->assertOk();

    pay_read($this->headers, $path)->assertOk()->assertJsonPath('data.id', $second)->assertJsonPath('data.can_start_payment', false)
        ->assertJsonPath('data.next_action.type', 'REDIRECT');

    cancel_payment($this->headers, $second)->assertOk();
    pay_read($this->headers, $path)->assertOk()->assertJsonPath('data.id', $first['payment'])->assertJsonPath('data.status', 'REFUNDED')
        ->assertJsonPath('data.can_start_payment', true);
    lose_hold();
    pay_read(session_for($this->patient), $path)->assertOk()->assertJsonPath('data.can_start_payment', false);
});

it('takes the cancel back when the payer goes on with the payment whose cancel failed', function () {
    $gateway = scripted_cancel();
    $case = open_payment($this->headers, $this->slots[0]);
    $gateway->cancel = fn () => throw new PaymentsUnavailable; // never reached the provider
    cancel_payment($this->headers, $case['payment'])->assertStatus(503);

    pay($this->headers, $case['appointment'])->assertCreated()->assertJsonPath('data.id', $case['payment']);
    $this->travel(21)->minutes();
    money_arrives($gateway, $case['payment']);

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'payments.cancel_withdrawn')->count())->toBe(1);
});

it('keeps the mark when one of two overlapping cancels is refused and the other accepted', function () {
    $gateway = scripted_cancel();
    $case = open_payment($this->headers, $this->slots[0]);
    $inner = false;
    $gateway->cancel = function (string $id) use ($gateway, $case, &$inner) {
        if (! $inner) {
            $inner = true;
            // The second cancel runs, and is refused, while the first one waits for the provider.
            cancel_payment($this->headers, $case['payment'])->assertStatus(409);

            return $gateway->real->cancelPayment($id);
        }

        return $gateway->real->verifyPayment($id);
    };
    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    money_arrives($gateway, $case['payment']);

    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
});

it('remembers a cancel accepted on a payment that had just expired', function (PaymentStatus $closed) {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_says($case['payment'], $closed)->assertOk();

    cancel_payment($this->headers, $case['payment'])->assertOk()->assertJsonPath('data.status', $closed->value);
    cancel_payment($this->headers, $case['payment'])->assertOk();
    gateway_took($case['payment'])->assertOk();

    expect(DB::table('appointments')->value('status'))->not->toBe('CONFIRMED')
        ->and(DB::table('audit_logs')->where('action', 'payments.cancel_requested')->count())->toBe(1);
    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
})->with([PaymentStatus::Expired, PaymentStatus::Failed]);

it('returns money after a cancel whose answer was lost, and checks the payment at once', function (bool $providerClosed) {
    $gateway = scripted_cancel();
    $case = open_payment($this->headers, $this->slots[0]);
    Queue::fake([VerifyPayment::class]);
    $gateway->cancel = function (string $id) use ($gateway, $providerClosed) {
        if ($providerClosed) {
            $gateway->real->cancelPayment($id);
        }
        throw new PaymentsUnavailable;
    };

    cancel_payment($this->headers, $case['payment'])->assertStatus(503);
    Queue::assertPushed(VerifyPayment::class, fn (VerifyPayment $job) => $job->paymentId === $case['payment']);
    money_arrives($gateway, $case['payment']);

    expect(DB::table('appointments')->value('status'))->not->toBe('CONFIRMED');
    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
})->with(['the provider closed it' => true, 'it never got there' => false]);

it('returns money that arrived between a lost cancel and a second press of cancel', function () {
    $gateway = scripted_cancel();
    $case = open_payment($this->headers, $this->slots[0]);
    $gateway->cancel = fn () => throw new PaymentsUnavailable;
    Queue::fake([VerifyPayment::class]);
    cancel_payment($this->headers, $case['payment'])->assertStatus(503);
    $gateway->real->settle(provider_id($case['payment']), PaymentStatus::Paid);
    $gateway->cancel = null;

    cancel_payment($this->headers, $case['payment'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_already_paid');
    app()->instance(PaymentGatewayInterface::class, $gateway->real);

    returned_in_full($case['payment'], 'PAYMENT_CANCELLED_BY_PAYER');
});

it('keeps the backfilled mark only of a cancel that closed its payment', function () {
    $refused = open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($refused['payment']), PaymentStatus::Authorized);
    cancel_payment($this->headers, $refused['payment'])->assertStatus(409);
    gateway_says($refused['payment'], PaymentStatus::Expired)->assertOk();
    $accepted = open_payment($this->headers, $this->slots[1]);
    cancel_payment($this->headers, $accepted['payment'])->assertOk();
    DB::table('payments')->update(['payer_cancel_requested_at' => now()]); // what the old backfill did to both

    (require database_path('migrations/2027_01_01_060000_unmark_cancels_the_provider_refused.php'))->up();

    expect(DB::table('payments')->whereNotNull('payer_cancel_requested_at')->pluck('id')->all())->toBe([$accepted['payment']]);
});

it('keeps the first note when set-aside money is rejected twice', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_took($case['payment'], 100)->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    [, $staff] = admin_session(Role::FinanceOfficer);
    decide($staff, $refund, 'reject')->assertOk();
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/admin/refunds/{$refund}/reject", ['reason' => 'A second look'], [...$staff, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertOk()->assertJsonPath('data.decision_note', 'Checked the cancellation');
});

/* Review 6P-4 m-1: a payment the payer asked to cancel hands out no link in any read, however the cancel ended. */

it('gives no payment link while the cancel stands, until the payer asks for the payment again', function (string $way) {
    $gateway = scripted_cancel();
    $case = open_payment($this->headers, $this->slots[0]);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.cancel_requested', false)->assertJsonPath('data.next_action.type', 'REDIRECT');
    $gateway->cancel = match ($way) {
        'no answer' => fn () => throw new PaymentsUnavailable,
        'our lock timed out' => fn () => throw new PaymentBusy,
        'the provider does not know it' => null,
    };
    $gateway->verify = $way === 'the provider does not know it' ? fn () => null : null;
    cancel_payment($this->headers, $case['payment'])->assertStatus(['no answer' => 503, 'our lock timed out' => 409, 'the provider does not know it' => 409][$way]);

    foreach (["payments/{$case['payment']}", "appointments/{$case['appointment']}/payment", 'payments/latest'] as $path) {
        pay_read($this->headers, $path)->assertOk()->assertJsonPath('data.id', $case['payment'])->assertJsonPath('data.cancel_requested', true)
            ->assertJsonPath('data.next_action', null)->assertJsonPath('data.can_start_payment', false);
    }

    pay($this->headers, $case['appointment'])->assertCreated()->assertJsonPath('data.id', $case['payment'])
        ->assertJsonPath('data.cancel_requested', false)->assertJsonPath('data.next_action.type', 'REDIRECT');
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.cancel_requested', false)->assertJsonPath('data.next_action.type', 'REDIRECT');
    money_arrives($gateway, $case['payment']);

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('refunds')->count())->toBe(0);
    pay_read($this->headers, "payments/{$case['payment']}")->assertOk()->assertJsonPath('data.cancel_requested', false);
})->with(['no answer', 'our lock timed out', 'the provider does not know it']);

/* D-10e and D-10f (owner, 2026-12-23): the two-person actions on money set aside for Finance. */

/** Proof files go to a faked private disk and a scanner that knows only EICAR. */
function proof_store(): void
{
    Storage::fake((string) config('mediconnect.credentials.disk'));
    app()->instance(MalwareScanner::class, new FakeMalwareScanner);
}

/** @return array<string, string> a signed-in Finance officer */
function finance(): array
{
    return admin_session(Role::FinanceOfficer)[1];
}

function ask(array $headers, string $refundId, string $action, array $extra = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->post("/api/v1/admin/refunds/{$refundId}/actions", ['action' => $action, 'reason' => 'Checked with the provider', ...$extra],
        [...$headers, 'Accept' => 'application/json', 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function answer_to(array $headers, string $refundId, ?string $actionId = null, string $decision = 'approve', ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();
    $actionId ??= (string) DB::table('refund_actions')->where('refund_id', $refundId)->latest('id')->value('id');

    return test()->postJson("/api/v1/admin/refunds/{$refundId}/actions/{$actionId}/{$decision}", ['reason' => 'Second person agrees'],
        [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

/** @return array<string, mixed> */
function manual_proof(string $content = '%PDF-1.4 synthetic transfer slip'): array
{
    return ['method' => 'BANK_TRANSFER', 'reference' => 'SYN-TRF-001', 'returned_on' => '2027-03-03', 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', $content)];
}

/** @return array{appointment: string, payment: string, refund: string} a paid answer without a usable amount */
function zero_entry(array $headers, string $slotId): array
{
    $case = open_payment($headers, $slotId);
    gateway_took($case['payment'], 0)->assertOk();

    return [...$case, 'refund' => (string) DB::table('refunds')->value('id')];
}

/** @return array{appointment: string, payment: string, refund: string} a wrong amount whose return the provider refused */
function refused_return(array $headers, string $slotId, array $finance): array
{
    $case = open_payment($headers, $slotId);
    gateway_took($case['payment'], 100)->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    fake_gateway()->settleRefund(provider_id($case['payment']), $refund, 'FAILED');
    decide($finance, $refund)->assertOk();
    expect(refund_row($refund)->status)->toBe('FAILED');

    return [...$case, 'refund' => $refund];
}

function ledger_total(): int
{
    return (int) DB::table('financial_ledger')->sum(DB::raw("CASE WHEN direction = 'D' THEN amount ELSE -amount END"));
}

function refund_postings(): int
{
    return DB::table('payment_transactions')->where('transaction_type', 'REFUND')->count();
}

it('closes an entry without an amount only with two people, and the patient can pay again', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    [$first, $second] = [finance(), finance()];
    $this->getJson('/api/v1/admin/refunds', $first)->assertJsonPath('data.0.available_actions', ['CLOSE']);
    $key = (string) Str::uuid7();

    ask($first, $case['refund'], 'RESEND')->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    ask($first, $case['refund'], 'CLOSE', key: $key)->assertOk()->assertJsonPath('data.actions.0.status', 'PENDING')
        ->assertJsonPath('data.actions.0.can_approve', false)->assertJsonPath('data.available_actions', []);
    ask($first, $case['refund'], 'CLOSE', key: $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    ask($second, $case['refund'], 'CLOSE')->assertStatus(409)->assertJsonPath('reason_code', 'action_pending');
    answer_to($first, $case['refund'])->assertForbidden();
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');

    $approval = (string) Str::uuid7();
    answer_to($second, $case['refund'], key: $approval)->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.actions.0.status', 'APPROVED');
    answer_to($second, $case['refund'], key: $approval)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    answer_to($second, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'already_decided');

    pay_read($this->headers, "payments/{$case['payment']}")->assertJsonPath('data.under_review', false)->assertJsonPath('data.refund.status', 'CLOSED');
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated();
    expect(DB::table('payment_transactions')->count())->toBe(0)
        ->and(DB::table('notifications')->where('type', 'payments.check_completed')->value('data'))->toContain('We finished checking your payment. Open the app for your booking.')
        ->and(DB::table('audit_logs')->where('action', 'like', 'refunds.action%')->count())->toBe(2);
});

it('never closes an entry once an amount was received', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    [$first, $second] = [finance(), finance()];
    ask($first, $case['refund'], 'CLOSE')->assertOk();
    // The provider now says what it took.
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 500);

    answer_to($second, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'amount_received');

    expect(refund_row($case['refund']))->status->toBe('REQUESTED')->amount->toBe(500)
        ->and(DB::table('refund_actions')->value('status'))->toBe('REJECTED')
        ->and(app(PaymentLedger::class)->heldInSuspense($case['payment'], 'PHP'))->toBe(500);
    ask($first, $case['refund'], 'CLOSE')->assertStatus(409)->assertJsonPath('reason_code', 'amount_received');
    decide($first, $case['refund'])->assertOk();
    expect(refund_row($case['refund'])->status)->toBe('SUCCEEDED')->and(ledger_total())->toBe(0);
});

it('reopens a closed entry when money is reported after all', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    ask(finance(), $case['refund'], 'CLOSE')->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    gateway_took($case['payment'], 65000, eventId: 'evt_late')->assertOk();
    gateway_took($case['payment'], 65000, eventId: 'evt_late_2')->assertOk();

    expect(refund_row($case['refund']))->status->toBe('REQUESTED')->amount->toBe(65000)->approved_by->toBeNull()
        ->and(DB::table('payment_transactions')->count())->toBe(1)
        ->and(Payment::underReview($case['appointment']))->toBeTrue();
});

it('sends a refused return again with two people, and follows the new attempt', function () {
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);
    $second = finance();
    // Refused twice: the first resend fails too.
    fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'].'-2', 'FAILED');

    ask($finance, $case['refund'], 'RESEND')->assertOk();
    answer_to($finance, $case['refund'])->assertForbidden();
    answer_to($second, $case['refund'])->assertOk();
    expect(refund_row($case['refund']))->status->toBe('FAILED')->send_attempt->toBe(2)->and(refund_postings())->toBe(0);
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertStatus(409);

    ask($second, $case['refund'], 'RESEND')->assertOk();
    answer_to($finance, $case['refund'])->assertOk();
    app(SystemRefunds::class)->send($case['refund']);
    app(ReconcilePayments::class)->handle();

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->send_attempt->toBe(3)->amount->toBe(100)
        ->and(refund_postings())->toBe(1)->and(ledger_total())->toBe(0)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([100, 100, 100]); // two refused submissions, one sent
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated();
});

it('follows the provider instead of returning twice when an old refusal turns into a success', function (string $when, string $action) {
    proof_store();
    $first = finance();
    $case = refused_return($this->headers, $this->slots[0], $first);
    $succeeds = fn () => fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'], 'SUCCEEDED');
    $extra = $action === 'MANUAL_RETURN' ? manual_proof() : [];
    if ($when === 'before the request') {
        $succeeds();
        ask($first, $case['refund'], $action, $extra)->assertStatus(409)->assertJsonPath('reason_code', 'provider_has_refund');
    } else {
        ask($first, $case['refund'], $action, $extra)->assertOk();
        $succeeds();
        answer_to(finance(), $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'provider_has_refund');
        expect(DB::table('refund_actions')->value('status'))->toBe('REJECTED');
    }

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->returned_manually_at->toBeNull()
        ->and(refund_postings())->toBe(1)->and(ledger_total())->toBe(0)
        ->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([100]);
})->with(['before the request', 'between request and approval'])->with(['RESEND', 'MANUAL_RETURN']);

it('records a return made another way with proof and two people, once, and flags a later return by the provider', function () {
    proof_store();
    [$first, $second] = [finance(), finance()];
    $case = refused_return($this->headers, $this->slots[0], $first);
    $key = (string) Str::uuid7();

    ask($first, $case['refund'], 'MANUAL_RETURN')->assertStatus(422)->assertJsonValidationErrors(['method', 'reference', 'returned_on', 'proof']);
    ask($first, $case['refund'], 'MANUAL_RETURN', [...manual_proof(), 'returned_on' => '2027-03-04'])->assertStatus(422)->assertJsonValidationErrors(['returned_on']);
    ask($first, $case['refund'], 'RESEND', manual_proof())->assertStatus(422);
    ask($first, $case['refund'], 'MANUAL_RETURN', manual_proof(), $key)->assertOk()->assertJsonPath('data.actions.0.proof_scan_status', 'CLEAN')->assertJsonPath('data.actions.0.reference', 'SYN-TRF-001');
    ask($first, $case['refund'], 'MANUAL_RETURN', manual_proof('%PDF-1.4 another slip'), $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    $action = (string) DB::table('refund_actions')->value('id');
    $path = (string) DB::table('refund_actions')->value('proof_path');
    expect(Storage::disk((string) config('mediconnect.credentials.disk'))->get($path))->not->toContain('synthetic transfer slip');
    pay_read($this->headers, "admin/refunds/{$case['refund']}/actions/{$action}/proof")->assertForbidden();
    pay_read($second, "admin/refunds/{$case['refund']}/actions/{$action}/proof")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    answer_to($first, $case['refund'])->assertForbidden();

    answer_to($second, $case['refund'])->assertOk()->assertJsonPath('data.status', 'SUCCEEDED');
    expect(refund_row($case['refund'])->returned_manually_at)->not->toBeNull()->and(refund_postings())->toBe(1)->and(ledger_total())->toBe(0)
        ->and(ledger_lines())->toContain('REFUND MANUAL_RETURN_CLEARING C 100')
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_logs')->where('action', 'refunds.proof_read')->count())->toBe(1);
    pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated();

    // The provider sends its own after all: the books keep one return and a person is told.
    fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'], 'SUCCEEDED');
    app(SystemRefunds::class)->send($case['refund']);
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->needs_review_at->not->toBeNull()
        ->and(refund_postings())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->get()->filter(fn ($r) => str_contains((string) json_encode($r), 'RETURNED_TWICE'))->count())->toBe(1);
});

it('returns a second charge by hand: the payment is REFUNDED, the first one stays, and the report counts it once', function () {
    proof_store();
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_says($case['payment'], PaymentStatus::Failed)->assertOk();
    $second = pay($this->headers, $case['appointment'], ['method' => 'MAYA'])->assertCreated()->json('data.id');
    fake_gateway()->settle(provider_id($second), PaymentStatus::Paid);
    gateway_says($case['payment'], PaymentStatus::Paid, 'evt_2')->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    [$first, $other] = [finance(), finance()];
    fake_gateway()->settleRefunds(provider_id($second), 'FAILED');
    decide($first, $refund)->assertOk();

    ask($first, $refund, 'MANUAL_RETURN', manual_proof())->assertOk();
    answer_to($other, $refund)->assertOk();

    expect(DB::table('payments')->where('id', $second)->first(['status', 'refunded_amount']))->toEqual((object) ['status' => 'REFUNDED', 'refunded_amount' => 65000])
        ->and(DB::table('payments')->where('id', $case['payment'])->value('status'))->toBe('PAID')
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(ledger_total())->toBe(0);
    app('auth')->forgetGuards();
    $report = $this->getJson('/api/v1/admin/reports?from=2027-03-03&to=2027-03-03', $first)->assertOk()->json('data.money.refunds');
    expect($report)->toHaveCount(1)->and($report[0])->status->toBe('SUCCEEDED')->count->toBe(1)->amount->toBe(65000);
});

it('keeps an infected or unscanned proof from being approved or read, and lets a request be taken back', function () {
    proof_store();
    [$first, $second] = [finance(), finance()];
    $case = refused_return($this->headers, $this->slots[0], $first);
    ask($first, $case['refund'], 'MANUAL_RETURN', manual_proof('%PDF-1.4 '.FakeMalwareScanner::EICAR))->assertOk()->assertJsonPath('data.actions.0.proof_scan_status', 'QUARANTINED');
    $action = (string) DB::table('refund_actions')->value('id');

    answer_to($second, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'proof_not_available');
    pay_read($second, "admin/refunds/{$case['refund']}/actions/{$action}/proof")->assertStatus(409);
    answer_to($first, $case['refund'], decision: 'reject')->assertOk()->assertJsonPath('data.status', 'FAILED')->assertJsonPath('data.available_actions', ['RESEND', 'MANUAL_RETURN']);
    answer_to($second, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'already_decided');
});

it('lets nobody but Finance, and nobody with a part in the booking, ask or approve', function () {
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);

    ask($this->headers, $case['refund'], 'RESEND')->assertForbidden();
    ask($this->doctorHeaders, $case['refund'], 'RESEND')->assertForbidden();
    ask($this->managerHeaders, $case['refund'], 'RESEND')->assertForbidden();
    ask(admin_session(Role::SupportAgent)[1], $case['refund'], 'RESEND')->assertForbidden();
    ask([], $case['refund'], 'RESEND')->assertUnauthorized();
    // A Finance officer whose own money it is, is part of it.
    [$payer, $asPayer] = admin_session(Role::FinanceOfficer);
    DB::table('payments')->update(['payer_user_id' => $payer->id]);
    ask($asPayer, $case['refund'], 'RESEND')->assertForbidden();
    ask($finance, (string) Str::uuid7(), 'RESEND')->assertNotFound();

    expect(DB::table('refund_actions')->count())->toBe(0);
});

it('keeps two different people on an approval in PostgreSQL too', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    ask(finance(), $case['refund'], 'CLOSE')->assertOk();

    expect(fn () => DB::transaction(fn () => DB::table('refund_actions')->update(['status' => 'APPROVED', 'decided_by' => DB::raw('requested_by'), 'decided_at' => now()])))
        ->toThrow(QueryException::class);
});

/* Review 6P-6: M-1 (every submission number is asked about) and M-2 (an amount found without a webhook). */

/** @return array{appointment: string, payment: string, refund: string} refused once, sent again, the second submission answering $second */
function resent_return(array $headers, string $slotId, array $finance, string $second): array
{
    $case = refused_return($headers, $slotId, $finance);
    fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'].'-2', $second);
    ask($finance, $case['refund'], 'RESEND')->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    return $case;
}

function provider_answers(array $case, int $attempt, string $status): void
{
    fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'].($attempt === 1 ? '' : "-{$attempt}"), $status);
}

function expect_returned_twice(string $refundId): void
{
    expect(refund_row($refundId))->review_reason->toBe('RETURNED_TWICE')->needs_review_at->not->toBeNull()
        ->and(refund_postings())->toBe(1)->and(ledger_total())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->get()->filter(fn ($r) => str_contains((string) json_encode($r), 'RETURNED_TWICE'))->count())->toBe(1);
}

it('flags a second return when the first submission succeeds after the second was confirmed (M-1 a)', function () {
    $finance = finance();
    $case = resent_return($this->headers, $this->slots[0], $finance, 'SUCCEEDED');
    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->needs_review_at->toBeNull();

    provider_answers($case, 1, 'SUCCEEDED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();
    app(SystemRefunds::class)->send($case['refund']);

    expect_returned_twice($case['refund']);
});

it('keeps the highest number when it goes back to an older submission, and flags both held (M-1 b)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'PENDING');
    provider_answers($case, 1, 'SUCCEEDED');
    app(SystemRefunds::class)->send($case['refund']);

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->send_attempt->toBe(2)->followed_attempt->toBe(1);
    provider_answers($case, 2, 'SUCCEEDED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();
    expect_returned_twice($case['refund']);
});

it('refuses a manual return when a newer submission than the followed one succeeded (M-1 c)', function () {
    proof_store();
    $finance = finance();
    $case = resent_return($this->headers, $this->slots[0], $finance, 'PENDING');
    provider_answers($case, 2, 'FAILED');
    provider_answers($case, 1, 'PENDING');
    app(SystemRefunds::class)->send($case['refund']);
    provider_answers($case, 1, 'FAILED');
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->status->toBe('FAILED')->send_attempt->toBe(2)->followed_attempt->toBe(1);

    provider_answers($case, 2, 'SUCCEEDED');
    ask($finance, $case['refund'], 'MANUAL_RETURN', manual_proof())->assertStatus(409)->assertJsonPath('reason_code', 'provider_has_refund');
    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->returned_manually_at->toBeNull()->and(refund_postings())->toBe(1);

    provider_answers($case, 1, 'SUCCEEDED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();
    expect_returned_twice($case['refund']);
});

it('flags a manual return when a submission the system had moved away from succeeds later (M-1 c)', function () {
    proof_store();
    $finance = finance();
    $case = resent_return($this->headers, $this->slots[0], $finance, 'PENDING');
    provider_answers($case, 2, 'FAILED');
    app(SystemRefunds::class)->send($case['refund']);
    ask($finance, $case['refund'], 'MANUAL_RETURN', manual_proof())->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    provider_answers($case, 2, 'SUCCEEDED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();

    expect_returned_twice($case['refund']);
});

it('finds an amount for an entry of zero without a webhook, open or closed, at most hourly (M-2)', function (bool $closed) {
    $case = zero_entry($this->headers, $this->slots[0]);
    if ($closed) {
        ask(finance(), $case['refund'], 'CLOSE')->assertOk();
        answer_to(finance(), $case['refund'])->assertOk();
    }
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();
    $verified = DB::table('payments')->where('id', $case['payment'])->value('last_verified_at');
    expect($verified)->not->toBeNull();

    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 500);
    $this->travel(10)->minutes();
    app(ReconcilePayments::class)->handle();
    expect(refund_row($case['refund'])->amount)->toBe(0)->and(DB::table('payments')->where('id', $case['payment'])->value('last_verified_at'))->toBe($verified);

    $this->travel(60)->minutes();
    app(ReconcilePayments::class)->handle();
    app(ReconcilePayments::class)->handle();

    expect(refund_row($case['refund']))->status->toBe('REQUESTED')->amount->toBe(500)
        ->and(app(PaymentLedger::class)->heldInSuspense($case['payment'], 'PHP'))->toBe(500)
        ->and(DB::table('payment_transactions')->count())->toBe(1);
})->with(['open' => false, 'closed' => true]);

it('gives a followed return a new deadline and still hears a late confirmation after flagging it (m-2)', function () {
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);
    $this->travel(5)->days();
    provider_answers($case, 1, 'PENDING');
    ask(finance(), $case['refund'], 'RESEND')->assertStatus(409)->assertJsonPath('reason_code', 'provider_has_refund');
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->status->toBe('PROCESSING')->needs_review_at->toBeNull();

    $this->travel(4)->days();
    app(ReconcilePayments::class)->handle();
    expect(refund_row($case['refund']))->review_reason->toBe('UNCONFIRMED');

    provider_answers($case, 1, 'SUCCEEDED');
    $this->travel(25)->hours();
    app(ReconcilePayments::class)->handle();
    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->needs_review_at->toBeNull()->and(refund_postings())->toBe(1);
});

it('tells Finance about a refund that needs review, lists it first with a count, and gives the reason (m-1)', function () {
    $finance = finance();
    $case = resent_return($this->headers, $this->slots[0], $finance, 'SUCCEEDED');
    provider_answers($case, 1, 'SUCCEEDED');
    $told = fn () => DB::table('notifications')->where('type', 'payments.refund_review')->where('data', 'like', "%{$case['refund']}%");
    $before = $told()->count();
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();

    $officer = finance();
    expect($told()->count())->toBeGreaterThan($before)
        ->and($told()->pluck('notifiable_id')->all())->not->toContain(DB::table('payments')->value('payer_user_id'));
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds?needs_review=1', $officer)->assertOk()->assertJsonPath('meta.needs_review_count', 1)
        ->assertJsonPath('data.0.id', $case['refund'])->assertJsonPath('data.0.review_reason', 'RETURNED_TWICE')->assertJsonPath('data.0.available_actions', ['HANDLED_OUTSIDE']);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $officer)->assertJsonCount(0, 'data')->assertJsonPath('meta.needs_review_count', 1);
});

it('shows Finance an amount the provider named without a currency, and refuses to close it (m-3)', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_took($case['payment'], 500, '')->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    $finance = finance();

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds', $finance)->assertJsonPath('data.0.provider_reported.amount', 500)->assertJsonPath('data.0.available_actions', ['HANDLED_OUTSIDE']);
    ask($finance, $refund, 'CLOSE')->assertStatus(409)->assertJsonPath('reason_code', 'amount_reported');
    expect(DB::table('refund_actions')->count())->toBe(0);
});

it('refuses a close when the provider names an amount only after the request (m-3)', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    ask(finance(), $case['refund'], 'CLOSE')->assertOk();
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 500, '');

    answer_to(finance(), $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'amount_reported');

    expect(refund_row($case['refund']))->status->toBe('REQUESTED')->reported_amount->toBe(500);
});

it('does not count a request whose maker was suspended or lost the Finance role (m-5)', function (string $how) {
    [$maker, $asMaker] = admin_session(Role::FinanceOfficer);
    $case = zero_entry($this->headers, $this->slots[0]);
    ask($asMaker, $case['refund'], 'CLOSE')->assertOk();
    $how === 'suspended' ? $maker->forceFill(['status' => UserStatus::Suspended])->save() : $maker->removeRole(Role::FinanceOfficer->value);
    $second = finance();

    answer_to($second, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'requester_not_eligible');
    expect(refund_row($case['refund'])->status)->toBe('REQUESTED')->and(DB::table('refund_actions')->value('status'))->toBe('PENDING');
    answer_to($second, $case['refund'], decision: 'reject')->assertOk();
})->with(['suspended', 'role removed']);

it('answers a proof PHP refused as too large with a validation error, not a server error (m-4)', function () {
    proof_store();
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);
    $refused = new UploadedFile(__FILE__, 'slip.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

    ask($finance, $case['refund'], 'MANUAL_RETURN', [...manual_proof(), 'proof' => $refused])->assertStatus(422)->assertJsonValidationErrors(['proof']);
});

it('says who may turn a request down, and keeps the proof from someone with a part in the money (n-1, n-4)', function () {
    proof_store();
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);
    ask($finance, $case['refund'], 'MANUAL_RETURN', manual_proof())->assertOk()->assertJsonPath('data.actions.0.can_reject', true);
    $action = (string) DB::table('refund_actions')->value('id');
    [$payer, $asPayer] = admin_session(Role::FinanceOfficer);
    DB::table('payments')->update(['payer_user_id' => $payer->id]);

    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds?status=FAILED', $asPayer)->assertJsonPath('data.0.actions.0.can_reject', false);
    pay_read($asPayer, "admin/refunds/{$case['refund']}/actions/{$action}/proof")->assertForbidden();
    answer_to($asPayer, $case['refund'], $action, 'reject')->assertForbidden();
});

it('leaves no proof file behind when the request cannot be saved (n-5)', function () {
    proof_store();
    $finance = finance();
    $case = refused_return($this->headers, $this->slots[0], $finance);
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'insert into "refund_actions"')) {
            throw new RuntimeException('Synthetic failure after the insert.');
        }
    });

    ask($finance, $case['refund'], 'MANUAL_RETURN', manual_proof())->assertStatus(500);

    expect(Storage::disk((string) config('mediconnect.credentials.disk'))->allFiles('refund-proofs'))->toBe([])
        ->and(DB::table('refund_actions')->count())->toBe(0);
});

// D-10g: handled outside.
function outside_fields(): array
{
    return ['reference' => 'SYN-OUT-001', 'returned_on' => '2027-03-03'];
}

function returned_twice(object $test): array
{
    $finance = finance();
    $case = resent_return($test->headers, $test->slots[0], $finance, 'SUCCEEDED');
    provider_answers($case, 1, 'SUCCEEDED');
    $test->travel(61)->minutes();
    app(SystemRefunds::class)->send($case['refund']);

    return $case;
}

/** A third submission that left: the fake only knows what was submitted. */
function third_return(array $case): void
{
    $row = refund_row($case['refund']);
    DB::table('refunds')->where('id', $case['refund'])->update(['send_attempt' => 3, 'followed_attempt' => 1]);
    fake_gateway()->refundPayment(provider_id($case['payment']), "{$case['refund']}-3", (int) $row->amount, $row->currency);
    provider_answers($case, 3, 'SUCCEEDED');
}

it('handles a second return outside the books: the flag clears, nothing is posted or sent, and it stays listed (D-10g)', function () {
    $case = returned_twice($this);
    [$maker, $checker] = [finance(), finance()];
    $amount = (int) refund_row($case['refund'])->amount;
    $ledger = ledger_lines();
    $payment = DB::table('payments')->orderBy('id')->get()->toArray();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/refunds?needs_review=1', $maker)->assertJsonPath('data.0.available_actions', ['HANDLED_OUTSIDE'])->assertJsonPath('data.0.outside_books.amount', $amount);

    ask($maker, $case['refund'], 'HANDLED_OUTSIDE')->assertStatus(422)->assertJsonValidationErrors(['reference', 'returned_on']);
    ask($maker, $case['refund'], 'HANDLED_OUTSIDE', [...outside_fields(), 'method' => 'CASH'])->assertStatus(422)->assertJsonValidationErrors(['method']);
    ask($maker, $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk()->assertJsonPath('data.actions.1.reference', 'SYN-OUT-001');
    answer_to($maker, $case['refund'])->assertForbidden();
    answer_to($checker, $case['refund'])->assertOk()->assertJsonPath('data.review_reason', null)->assertJsonPath('data.needs_review_at', null)
        ->assertJsonPath('data.status', 'SUCCEEDED')->assertJsonPath('data.available_actions', [])->assertJsonPath('data.outside_books.amount', $amount);

    expect(ledger_lines())->toBe($ledger)->and(DB::table('payments')->orderBy('id')->get()->toArray())->toEqual($payment)
        ->and(DB::table('refunds')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'refunds.action_approved')->count())->toBe(2);

    // The same two returns, seen again: nothing is flagged.
    $this->travel(2)->hours();
    app(ReconcilePayments::class)->handle();
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->needs_review_at->toBeNull()->review_reason->toBeNull();
    app('auth')->forgetGuards();
    $checker = finance();
    $this->getJson('/api/v1/admin/refunds?outside_books=1', $checker)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $case['refund']);
});

it('flags a handled refund again when another return appears, and refuses an approval that did not see it (D-10g)', function () {
    $case = returned_twice($this);
    $finance = finance();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    third_return($case);

    answer_to($finance, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'new_return');
    expect(refund_row($case['refund']))->review_reason->toBe('RETURNED_TWICE')->handled_outside_at->toBeNull();

    answer_to($finance, $case['refund'], null, 'reject')->assertOk();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($finance, $case['refund'])->assertOk()->assertJsonPath('data.outside_books.amount', 2 * (int) refund_row($case['refund'])->amount);
});

it('flags again when a return appears after handling', function () {
    $case = returned_twice($this);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();
    third_return($case);
    $this->travel(2)->hours();
    app(SystemRefunds::class)->send($case['refund']);

    expect(refund_row($case['refund']))->review_reason->toBe('RETURNED_TWICE')->and(refund_postings())->toBe(1);
});

it('settles a zero entry whose named amount cannot be booked, and books nothing when the provider speaks again (D-10g)', function () {
    $case = open_payment($this->headers, $this->slots[0]);
    gateway_took($case['payment'], 500, '')->assertOk();
    $refund = (string) DB::table('refunds')->value('id');
    $ledger = ledger_lines();
    $checker = finance();

    ask(finance(), $refund, 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($checker, $refund)->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.needs_review_at', null)
        ->assertJsonPath('data.available_actions', [])->assertJsonPath('data.outside_books.amount', 500);
    expect(ledger_lines())->toBe($ledger);

    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 500, 'PHP');
    app(PaymentSettlement::class)->recordLateAmount($case['payment']);
    expect(refund_row($refund))->status->toBe('CLOSED')->amount->toBe(0)->review_reason->toBe('REPORTED_AFTER_HANDLED')
        ->and(ledger_lines())->toBe($ledger);

    ask(finance(), $refund, 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($checker, $refund)->assertOk();
    app(PaymentSettlement::class)->recordLateAmount($case['payment']);
    expect(refund_row($refund))->needs_review_at->toBeNull();
});

it('is offered for nothing else (D-10g)', function (string $state) {
    $case = $state === 'refused return' ? refused_return($this->headers, $this->slots[0], finance()) : zero_entry($this->headers, $this->slots[0]);

    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    expect(DB::table('refund_actions')->where('action', 'HANDLED_OUTSIDE')->count())->toBe(0);
})->with(['refused return', 'zero entry without a named amount']);

/*
 * Increment 8-2: the consultation of an online appointment. It is made on confirmation through the real payment path (booking online is
 * still off, so the booking is turned ONLINE before it is paid), and ending it is what starts the doctor's payout wait.
 */

/** @return array{appointment: string, payment: string, consultation: string} a paid ONLINE booking for 2027-03-08 09:00 Manila */
function online_paid(object $test, int $slot = 0): array
{
    $booking = pay_booking($test->headers, $test->slots[$slot]);
    $payment = pay($test->headers, $booking['appointment'])->assertCreated()->json('data.id');
    made_online($booking['appointment']);
    gateway_says($payment, PaymentStatus::Paid, 'evt_'.$payment)->assertOk();

    return ['appointment' => $booking['appointment'], 'payment' => $payment,
        'consultation' => (string) DB::table('consultations')->where('appointment_id', $booking['appointment'])->value('id')];
}

function manila(string $time): CarbonImmutable
{
    return CarbonImmutable::parse("2027-03-08 {$time}", 'Asia/Manila');
}

function visit_act(array $headers, string $consultationId, string $action, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/consultations/{$consultationId}/{$action}", [], [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

/** @return array{0: string, 1: string} the appointment's and the consultation's status */
function visit_statuses(array $case): array
{
    return [(string) DB::table('appointments')->where('id', $case['appointment'])->value('status'), (string) DB::table('consultations')->where('id', $case['consultation'])->value('status')];
}

function completions(string $appointmentId): int
{
    return DB::table('appointment_status_history')->where('appointment_id', $appointmentId)->where('to_status', 'COMPLETED')->count();
}

it('opens one consultation and room record when an online booking is confirmed, and none for a clinic visit (8-2)', function () {
    confirmed_paid($this);
    expect(DB::table('consultations')->count())->toBe(0);

    $case = online_paid($this, 1);
    gateway_says($case['payment'], PaymentStatus::Paid, 'evt_again')->assertOk();

    $room = DB::table('video_rooms')->sole();
    expect(DB::table('consultations')->sole())->id->toBe($case['consultation'])->status->toBe('SCHEDULED')->consultation_type->toBe('ONLINE')
        ->clinic_location_id->toBeNull()->video_room_id->toBe($room->id)
        ->and($room)->consultation_id->toBe($case['consultation'])->status->toBe('CREATED')
        ->and(CarbonImmutable::parse($room->opens_at)->equalTo(manila('09:25')->subMinutes(15)))->toBeTrue()
        ->and(DB::table('care_relationships')->count())->toBe(0);
    pay_read($this->headers, "consultations/{$case['consultation']}")->assertOk()->assertJsonPath('data.status', 'SCHEDULED')->assertJsonPath('data.appointment_id', $case['appointment']);
});

it('runs an online visit, completing the appointment once, and only then starts the payout wait (8-2)', function () {
    set_platform_rate(1000);
    $case = online_paid($this);
    $doctorId = $this->doctor->id;
    $this->travelTo(manila('08:50'));
    $doctor = doctor_session($this);
    $startKey = (string) Str::uuid7();

    visit_act($doctor, $case['consultation'], 'start', $startKey)->assertOk()->assertJsonPath('data.status', 'IN_PROGRESS');
    visit_act($doctor, $case['consultation'], 'start', $startKey)->assertOk();
    visit_act($doctor, $case['consultation'], 'start')->assertOk();
    expect(visit_statuses($case))->toBe(['IN_PROGRESS', 'IN_PROGRESS']);
    visit_act($doctor, $case['consultation'], 'end')->assertStatus(409)->assertJsonPath('reason_code', 'before_start');
    visit_act($doctor, $case['consultation'], 'interrupt')->assertOk();
    visit_act($doctor, $case['consultation'], 'interrupt')->assertOk();
    expect(visit_statuses($case))->toBe(['INTERRUPTED', 'INTERRUPTED']);
    visit_act($doctor, $case['consultation'], 'resume')->assertOk();
    visit_act($doctor, $case['consultation'], 'resume')->assertOk();
    expect(visit_statuses($case))->toBe(['IN_PROGRESS', 'IN_PROGRESS'])->and(completions($case['appointment']))->toBe(0);

    // Neither the appointment's own complete nor its action list can finish it without ending the consultation.
    $this->travelTo(manila('09:30'));
    $doctor = doctor_session($this);
    appt_act($doctor, $case['appointment'], 'complete')->assertStatus(409)->assertJsonPath('reason_code', 'end_consultation');
    expect(pay_read($doctor, "appointments/{$case['appointment']}")->json('data.allowed_actions'))->not->toContain('complete')
        ->and(completions($case['appointment']))->toBe(0);
    [, $early] = admin_session(Role::FinanceOfficer);
    expect(withdrawable($early, $doctorId))->toBe(0);

    visit_act($doctor, $case['consultation'], 'end')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    $completedAt = CarbonImmutable::now();
    $this->travelTo($completedAt->addMinutes(5));
    visit_act(doctor_session($this), $case['consultation'], 'end')->assertOk();
    expect(visit_statuses($case))->toBe(['COMPLETED', 'COMPLETED'])->and(completions($case['appointment']))->toBe(1)
        ->and(DB::table('video_rooms')->value('status'))->toBe('ENDED')
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBeLessThanOrEqual(1);
    foreach (['start', 'interrupt', 'resume'] as $action) {
        visit_act(doctor_session($this), $case['consultation'], $action)->assertStatus(409);
    }

    $this->travelTo($completedAt->addDays(3)->subSeconds(90));
    [$maker] = finance_pair();
    $this->travelTo($completedAt->addDays(3)->subSecond());
    expect(withdrawable($maker, $doctorId))->toBe(0);
    $this->travelTo($completedAt->addDays(3));
    expect(withdrawable($maker, $doctorId))->toBe(58500);
});

it('starts and resumes only while joining is open, and only for the doctor of the visit (8-2)', function () {
    $case = online_paid($this);

    $this->travelTo(manila('08:44'));
    $doctor = doctor_session($this);
    visit_act($doctor, $case['consultation'], 'start')->assertStatus(409)->assertJsonPath('reason_code', 'too_early');
    visit_act(session_for($this->patient), $case['consultation'], 'start')->assertForbidden();
    [, $other] = verified_doctor('7654321', 'ACTIVE');
    visit_act($other, $case['consultation'], 'start')->assertNotFound();
    $this->travelTo(manila('09:51'));
    visit_act(doctor_session($this), $case['consultation'], 'start')->assertStatus(409)->assertJsonPath('reason_code', 'window_closed');
    $this->travelTo(manila('09:49'));
    $doctor = doctor_session($this);
    visit_act($doctor, $case['consultation'], 'start')->assertOk();
    visit_act($doctor, $case['consultation'], 'interrupt')->assertOk();
    $this->travelTo(manila('09:51'));
    visit_act($doctor, $case['consultation'], 'resume')->assertStatus(409)->assertJsonPath('reason_code', 'window_closed');
    // Ending is never too late.
    visit_act($doctor, $case['consultation'], 'end')->assertOk();
});

it('cancels the consultation and ends its room with the booking, and nothing starts afterwards (8-2)', function (string $how) {
    $case = online_paid($this);
    $this->travelTo(manila('08:50'));
    $doctor = doctor_session($this);
    if ($how === 'patient cancel') {
        cancel_it(session_for($this->patient), $case['appointment'])->assertOk();
    } else {
        if ($how === 'doctor cancel of an interrupted visit') {
            visit_act($doctor, $case['consultation'], 'start')->assertOk();
            cancel_it($doctor, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertStatus(409); // running
            visit_act($doctor, $case['consultation'], 'interrupt')->assertOk();
        }
        cancel_it($doctor, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk();
    }

    expect(visit_statuses($case)[1])->toBe('CANCELLED')->and(DB::table('video_rooms')->value('status'))->toBe('ENDED')
        ->and(completions($case['appointment']))->toBe(0);
    foreach (['start', 'resume', 'end'] as $action) {
        visit_act(doctor_session($this), $case['consultation'], $action)->assertStatus(409);
    }
})->with(['patient cancel', 'doctor cancel', 'doctor cancel of an interrupted visit']);

it('opens the consultation when a late payment brings an expired online booking back (8-2)', function () {
    $booking = pay_booking($this->headers, $this->slots[0]);
    $payment = pay($this->headers, $booking['appointment'])->assertCreated()->json('data.id');
    made_online($booking['appointment']);
    lose_hold();
    expect(DB::table('appointments')->value('status'))->toBe('EXPIRED')->and(DB::table('consultations')->count())->toBe(0);

    gateway_says($payment, PaymentStatus::Paid)->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('consultations')->value('status'))->toBe('SCHEDULED');
});

it('moves the room with the booking and does not hold up a clinic check-out or the walk-in estimates (8-2)', function () {
    $case = online_paid($this);
    $consultation = app(AppointmentConsultations::class);
    $consultation->moved(new AppointmentVisit($case['appointment'], $this->doctor->id, (string) DB::table('appointments')->value('patient_profile_id'), 'ONLINE', manila('10:00'), manila('10:20')));
    expect(CarbonImmutable::parse(DB::table('video_rooms')->value('closes_at'))->equalTo(manila('10:50')))->toBeTrue();

    $this->travelTo(manila('08:50'));
    visit_act(doctor_session($this), $case['consultation'], 'start')->assertOk();
    expect(app(ActiveConsultations::class)->inProgressFor($this->doctor->id))->toBe($case['consultation'])
        ->and(app(ActiveConsultations::class)->unfinishedFor($this->doctor->id))->toBeNull();
});

/* Review 6P-8. */

function checked_notices(): int
{
    return DB::table('notifications')->where('type', 'payments.check_completed')->count();
}

/** @return array<string, mixed> the refund as Finance sees it on a list */
function listed_refund(array $headers, string $query = 'needs_review=1'): array
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/admin/refunds?{$query}", $headers)->assertOk()->json('data.0');
}

/** @return array{appointment: string, payment: string, refund: string} an entry of zero whose provider named 500 without a currency */
function named_entry(array $headers, string $slotId): array
{
    $case = open_payment($headers, $slotId);
    gateway_took($case['payment'], 500, '', "evt_{$case['payment']}")->assertOk();

    return [...$case, 'refund' => (string) DB::table('refunds')->where('payment_id', $case['payment'])->value('id')];
}

function names(array $case, int $amount, string $currency = ''): void
{
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, $amount, $currency);
    app(PaymentSettlement::class)->recordLateAmount($case['payment']);
}

it('clears the flag and offers a new send when both returns on their way are refused (review 6P-8 M-1)', function () {
    $finance = finance();
    $case = resent_return($this->headers, $this->slots[0], $finance, 'PENDING');
    provider_answers($case, 1, 'PENDING');
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->review_reason->toBe('RETURNED_TWICE')->status->toBe('PROCESSING')
        ->and(listed_refund($finance))->toMatchArray(['available_actions' => [], 'outside_books' => null]);
    ask($finance, $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');

    provider_answers($case, 1, 'FAILED');
    provider_answers($case, 2, 'FAILED');
    $this->travel(25)->hours();
    app(ReconcilePayments::class)->handle();

    $officer = finance();
    expect(refund_row($case['refund']))->status->toBe('FAILED')->review_reason->toBe('REFUSED')->and(refund_postings())->toBe(0)
        ->and(listed_refund($officer))->toMatchArray(['available_actions' => ['RESEND', 'MANUAL_RETURN'], 'outside_books' => null]);
    ask($officer, $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    ask($officer, $case['refund'], 'RESEND')->assertOk();
});

it('takes a refused second return off a sent one and clears the flag (review 6P-8 M-1)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'SUCCEEDED');
    provider_answers($case, 1, 'PENDING');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();
    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->review_reason->toBe('RETURNED_TWICE')
        ->and(listed_refund(finance()))->toMatchArray(['available_actions' => [], 'outside_books' => null]);

    provider_answers($case, 1, 'FAILED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();

    expect(refund_row($case['refund']))->review_reason->toBeNull()->needs_review_at->toBeNull()->and(refund_postings())->toBe(1)
        ->and(listed_refund(finance(), 'status=SUCCEEDED'))->toMatchArray(['outside_books' => null]);
});

it('refuses to approve handled outside while another return is on its way (review 6P-8 M-1)', function () {
    $case = returned_twice($this);
    $checker = finance();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    third_return($case);
    provider_answers($case, 3, 'PENDING');

    answer_to($checker, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    expect(refund_row($case['refund']))->handled_outside_at->toBeNull()->review_reason->toBe('RETURNED_TWICE');
});

it('sets the flag in the same transaction as the returns (review 6P-8 n-2)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'SUCCEEDED');
    provider_answers($case, 1, 'SUCCEEDED');
    $base = DB::transactionLevel();
    $level = null;
    DB::listen(function ($query) use (&$level) {
        if (str_starts_with($query->sql, 'update "refunds"') && in_array('RETURNED_TWICE', $query->bindings, true)) {
            $level = DB::transactionLevel();
        }
    });
    $this->travel(61)->minutes();
    app(SystemRefunds::class)->send($case['refund']);

    expect($level)->toBeGreaterThan($base);
});

it('answers amount_changed when the named amount moves between the request and the approval (review 6P-8 M-2)', function () {
    $case = named_entry($this->headers, $this->slots[0]);
    $checker = finance();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk()->assertJsonPath('data.actions.0.provider_reported.amount', 500);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 90000, '');

    answer_to($checker, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'amount_changed');

    $audit = DB::table('audit_logs')->where('action', 'refunds.action_amount_changed')->sole();
    expect(json_decode($audit->changes, true))->toMatchArray(['asked_amount' => 500, 'reported_amount' => 90000])
        ->and(refund_row($case['refund']))->status->toBe('REQUESTED')->handled_outside_at->toBeNull()
        ->and(DB::table('refund_actions')->value('status'))->toBe('PENDING');
});

it('keeps the amount that was handled when the provider names another one (review 6P-8 M-2, n-1)', function () {
    $case = named_entry($this->headers, $this->slots[0]);
    $checker = finance();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($checker, $case['refund'])->assertOk();
    expect(checked_notices())->toBe(1);

    names($case, 900);

    $listed = listed_refund($checker);
    expect($listed['provider_reported']['amount'])->toBe(900)->and($listed['outside_books']['amount'])->toBe(500)
        ->and($listed['actions'][0]['provider_reported']['amount'])->toBe(500);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($checker, $case['refund'])->assertOk()->assertJsonPath('data.outside_books.amount', 900);
    expect(checked_notices())->toBe(1);
});

it('books nothing when the approval commits while the provider is being asked (review 6P-8 m-1)', function (int $amount, string $currency) {
    $case = named_entry($this->headers, $this->slots[0]);
    $checker = finance();
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    $ledger = ledger_lines();
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, $amount, $currency);
    $armed = $done = false;
    // Once the provider has answered: at the lock, or at an earlier look at the handled mark, whichever the code reaches first.
    $approve = function () use (&$armed, &$done, $case, $checker) {
        if ($armed && ! $done) {
            $done = true;
            fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid, 500, '');
            answer_to($checker, $case['refund'])->assertOk();
        }
    };
    Event::listen(TransactionBeginning::class, $approve);
    DB::listen(function ($query) use (&$armed, $approve) {
        if (str_starts_with($query->sql, 'update "payments" set "last_verified_at"')) {
            $armed = true;
        } elseif (str_contains($query->sql, '"handled_outside_at" is not null') && str_starts_with($query->sql, 'select * from "refunds" where "payment_id"')) {
            $approve();
        }
    });

    app(PaymentSettlement::class)->recordLateAmount($case['payment']);

    expect($done)->toBeTrue()->and(refund_row($case['refund']))->status->toBe('CLOSED')->amount->toBe(0)->review_reason->toBe('REPORTED_AFTER_HANDLED')
        ->and(ledger_lines())->toBe($ledger);
})->with(['usable' => [500, 'PHP'], 'another unusable amount' => [900, '']]);

it('brings an amount named after a normal close to Finance, and tells the patient once (review 6P-8 m-2, n-1)', function () {
    $case = zero_entry($this->headers, $this->slots[0]);
    $checker = finance();
    ask(finance(), $case['refund'], 'CLOSE')->assertOk();
    answer_to($checker, $case['refund'])->assertOk();
    $told = fn () => DB::table('notifications')->where('type', 'payments.refund_review')->count();
    $before = $told();

    names($case, 500);
    names($case, 500);

    expect($told())->toBeGreaterThan($before)
        ->and(listed_refund($checker))->toMatchArray(['id' => $case['refund'], 'review_reason' => 'REPORTED_AFTER_CLOSE', 'available_actions' => ['HANDLED_OUTSIDE']])
        ->and(DB::table('audit_logs')->where('action', 'refunds.needs_review')->count())->toBe(1);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to($checker, $case['refund'])->assertOk()->assertJsonPath('data.needs_review_at', null)->assertJsonPath('data.outside_books.amount', 500);
    expect(checked_notices())->toBe(1);
});

it('fills the reason of older flags and flags older closed entries with a named amount (review 6P-8 n-4)', function () {
    $case = returned_twice($this);
    $closed = named_entry(session_for(patient_account()), $this->slots[1]);
    DB::table('refunds')->where('id', $case['refund'])->update(['review_reason' => null]);
    $other = (string) DB::table('refunds')->where('payment_id', $closed['payment'])->value('id');
    DB::table('refunds')->where('id', $other)->update(['status' => 'CLOSED', 'approved_by' => account(Role::FinanceOfficer)->id, 'approved_at' => now(), 'needs_review_at' => null, 'review_reason' => null]);

    $migration = require database_path('migrations/2027_01_07_060000_keep_returns_on_their_way_and_handled_amounts.php');
    $migration->backfill();

    expect(refund_row($case['refund'])->review_reason)->toBe('RETURNED_TWICE')
        ->and(refund_row($other))->review_reason->toBe('REPORTED_AFTER_CLOSE')->needs_review_at->not->toBeNull();
});

it('lists window_closed for resume in the API document (review 6P-8 n-3)', function () {
    $document = json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true);

    expect((string) json_encode($document['paths']['/consultations/{id}/resume']['post']))->toContain('window_closed');
});

it('refuses a no-show for an online visit, so nothing becomes payable (review 6P-8 M-3)', function () {
    set_platform_rate(1000);
    $case = online_paid($this);
    $this->travelTo(manila('10:00'));
    $doctor = doctor_session($this);

    appt_act($doctor, $case['appointment'], 'no-show')->assertStatus(409)->assertJsonPath('reason_code', 'join_not_proven');
    app('auth')->forgetGuards();
    expect($this->getJson("/api/v1/appointments/{$case['appointment']}", $doctor)->assertOk()->json('data.allowed_actions'))->not->toContain('no_show')
        ->and(visit_statuses($case))->toBe(['CONFIRMED', 'SCHEDULED']);
    $this->travel(5)->days();
    expect(withdrawable(finance_pair()[0], $this->doctor->id))->toBe(0);
});

it('lists refunds with named amounts and requests with no new query per row (review 6P-8)', function () {
    $finance = finance();
    $case = named_entry(session_for(patient_account()), $this->slots[0]);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    $count = function () use ($finance) {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/admin/refunds?outside_books=1', $finance)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count();
    $one = $count();

    foreach ([1, 2] as $slot) {
        $next = open_payment(session_for(patient_account()), $this->slots[$slot]);
        gateway_took($next['payment'], 500, '', "evt_{$slot}")->assertOk();
        ask(finance(), (string) DB::table('refunds')->where('payment_id', $next['payment'])->value('id'), 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    }

    // Two more rows, no more queries: the conflict-of-interest check is asked once for the page (technical debt 5).
    $count(); // warm-up, as above: a first request also writes the token's last use
    expect($count() - $one)->toBe(0);
});

/* Review 6P-9. The states are in docs/decisions/refund-state-model.md; tests/Support/RefundStateModel.php is their expectation. */

/** Two people carry out an action through the real service. */
function two_people(array $people, string $refundId, string $action): void
{
    $service = app(FinanceActions::class);
    $manual = $action === 'MANUAL_RETURN';
    $service->request($refundId, $people[0], ['action' => $action, 'reason' => 'Checked', ...outside_fields(), ...($manual ? ['method' => 'BANK_TRANSFER'] : [])], $manual ? manual_proof()['proof'] : null);
    $id = (string) DB::table('refund_actions')->where('refund_id', $refundId)->where('status', 'PENDING')->value('id');
    if ($manual) {
        DB::table('refund_actions')->where('id', $id)->update(['proof_scan_status' => 'CLEAN']);
    }
    $service->approve($refundId, $id, $people[1], 'Agreed');
}

/**
 * Visits every state that can be reached from here, each once, and checks every step on the way. `$moves` gives what can happen next as
 * name => [what to do, the model afterwards].
 *
 * @return int the number of steps checked
 */
function walk_states(array $case, array $model, callable $moves, callable $check): int
{
    $cache = 'fake-gateway:'.provider_id($case['payment']);
    $seen = [];
    $steps = 0;
    $visit = function (array $model, string $path) use (&$visit, &$seen, &$steps, $case, $cache, $moves, $check) {
        $row = refund_row($case['refund']);
        $key = json_encode([$model, $row->status, $row->review_reason, $row->returns_seen, $row->returns_pending, $row->returns_handled, $row->followed_attempt, $row->reported_amount, $row->reported_currency]);
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        foreach ($moves($model) as $name => [$do, $next]) {
            $provider = Cache::get($cache);
            DB::beginTransaction();
            $do();
            $check($next, $row, "{$path} > {$name}");
            $steps++;
            $visit($next, "{$path} > {$name}");
            DB::rollBack();
            Cache::put($cache, $provider, now()->addDays(7));
        }
    };
    $visit($model, 'start');

    return $steps;
}

function finance_notices(): int
{
    return DB::table('notifications')->where('type', 'payments.refund_review')->count();
}

/** @return array{case: array<string, string>, money: array<string, array<string, int>>} an approved refund of this kind that is not sent yet */
function unsent_refund(object $test, string $kind): array
{
    Queue::fake([ProcessRefund::class]);
    if ($kind === RefundStateModel::SET_ASIDE) {
        $case = mismatched($test->headers, $test->slots[0]);
        decide(finance(), $case['refund'])->assertOk();
        $amount = 100;
    } elseif ($kind === RefundStateModel::SYSTEM) {
        $case = cancelled_with_open_payment($test->headers, $test->slots[0]);
        gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();
        $amount = 65000;
    } else {
        set_platform_rate(1000);
        $case = open_payment($test->headers, $test->slots[0]);
        gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();
        cancel_it($test->headers, $case['appointment'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
        decide(finance(), (string) DB::table('refunds')->value('id'))->assertOk();
        $amount = 65000;
    }
    $case['refund'] = (string) DB::table('refunds')->value('id');
    expect(refund_row($case['refund'])->status)->toBe('APPROVED');
    $owed = $kind === RefundStateModel::CANCELLATION ? ['DOCTOR_PAYABLE PHP' => -58500, 'PLATFORM_COMMISSION PHP' => -6500] : ['REFUND_PAYABLE PHP' => -$amount];

    return ['case' => $case, 'money' => ['' => ['GATEWAY_CLEARING PHP' => $amount] + $owed, 'PROVIDER' => [], 'HAND' => ['GATEWAY_CLEARING PHP' => $amount, 'MANUAL_RETURN_CLEARING PHP' => -$amount]]];
}

/** Whether reconciliation asks about this refund when it was last touched that long ago. */
function asked_after(string $refundId, int $minutes): bool
{
    DB::table('refunds')->where('id', $refundId)->update(['updated_at' => now()->subMinutes($minutes)]);
    Queue::fake();
    (new UniqueLock(Cache::store()))->release(new ProcessRefund($refundId));
    app(ReconcilePayments::class)->handle();

    return Queue::pushed(ProcessRefund::class, fn (ProcessRefund $job) => $job->refundId === $refundId)->isNotEmpty();
}

/**
 * Compares the application with the model (tests/Support/RefundStateModel.php) in every different combination of state, provider answers and
 * event, each on the shortest path, on the real database. A step that goes wrong is written down; it is not followed further when it left other facts.
 *
 * @return array{0: int, 1: array<string, string>} the number of steps, and what went wrong by step
 */
function walk_refund(object $test, string $kind, int $most, int $breaches): array
{
    proof_store();
    ['case' => $case, 'money' => $money] = unsent_refund($test, $kind);
    $people = [admin_session(Role::FinanceOfficer)[0], admin_session(Role::FinanceOfficer)[0]];
    $officers = User::query()->permission('refunds.approve')->count();
    $provider = new ScriptedRefundProvider(fake_gateway());
    app()->instance(PaymentGatewayInterface::class, $provider);
    $model = new RefundStateModel;
    $id = $case['refund'];
    $plan = $model->plan(RefundStateModel::start($kind), $most, $breaches);
    $reference = fn (int $n): string => $n === 1 ? $id : "{$id}-{$n}";
    $told = fn (string $type): int => DB::table('notifications')->where('type', "payments.{$type}")->count();

    $act = function (array $s, string $input) use ($provider, $people, $id, $reference): bool {
        [$what, $how] = [...explode('>', $input), ''];
        [$action, $trouble] = [...explode('@', $input), ''];
        $provider->held = $provider->submitted = [];
        foreach ($s['provider'] as $n => $held) {
            $provider->held[$reference($n)] = $held;
        }
        $provider->takes = $how ?: 'SUCCEEDED';
        $provider->link = match (true) {
            in_array($what, ['lost', 'dropped', 'down', 'changed'], true) => $what,
            $trouble !== '' => $trouble,
            default => 'up',
        };
        try {
            in_array($action, ['RESEND', 'MANUAL_RETURN', 'HANDLED_OUTSIDE'], true) ? two_people($people, $id, $action) : app(SystemRefunds::class)->send($id);
        } catch (PaymentsUnavailable|RefundNotDecidable) {
            return true;
        } finally {
            $provider->link = 'up';
        }

        return false;
    };
    $compare = function (array $s, array $next, string $input, bool $refused, array $before) use ($model, $id, $money, $officers, $provider, $told, $reference): array {
        $refund = Refund::query()->findOrFail($id);
        $new = fn (string $type): int => $told($type) - $before[$type];
        $number = $next['number'];
        $outside = $model->outsideBooks($next);
        $was = $s['provider'][$s['number']];
        $deadline = ($refund->resent_at ?? $refund->approved_at ?? $refund->created_at)->lte(now()->subHours(72));
        $is = ['status' => $refund->status, 'reason' => $refund->review_reason, 'flagged' => $refund->needs_review_at !== null,
            'sent' => $refund->returns_seen, 'on its way' => $refund->returns_pending, 'handled' => $refund->returns_handled,
            'number' => $refund->send_attempt, 'followed' => $refund->followed(), 'late' => $refund->status === 'PROCESSING' && $deadline,
            'actions' => FinanceActions::possible($refund), 'outside' => $refund->outsideBooks()['amount'] ?? 0,
            'postings' => refund_postings(), 'money' => ledger_net(), 'refunded' => (int) DB::table('payments')->value('refunded_amount'),
            'submitted' => $provider->submitted, 'finance told' => $new('refund_review'), 'told refunded' => $new('refunded'), 'told refused' => $new('refund_failed')];
        $should = ['status' => $next['status'], 'reason' => $next['reason'], 'flagged' => $next['reason'] !== null,
            'sent' => $next['sent'], 'on its way' => $next['way'], 'handled' => $next['handled'],
            'number' => $number, 'followed' => $next['followed'], 'late' => $next['late'],
            'actions' => $model->actions($next), 'outside' => $outside * $refund->amount,
            'postings' => $next['books'] === null ? 0 : 1, 'money' => $money[(string) $next['books']], 'refunded' => $next['books'] === null || $next['kind'] === RefundStateModel::SET_ASIDE ? 0 : 65000,
            'submitted' => $s['number'] === $number && $next['provider'][$number] !== $was ? [$reference($number)] : [],
            'finance told' => $next['reason'] !== null && $next['reason'] !== $s['reason'] ? $officers : 0,
            'told refunded' => $s['books'] === null && $next['books'] !== null ? 1 : 0, 'told refused' => $s['status'] !== 'FAILED' && $next['status'] === 'FAILED' ? 1 : 0];
        ksort($is['money']);
        ksort($should['money']);
        if (str_contains($input, '@') || preg_match('/^[A-Z]/', $input) === 1) {
            [$is['refused'], $should['refused']] = [$refused, $model->step($s, $input)[1]];
        }
        // Whose turn it is, for real: not asked just before the stated time, asked just after it.
        [$early, $due] = ['RUN' => [1, 3], 'HOUR' => [59, 61], 'DAY' => [23 * 60, 25 * 60], 'NEVER' => [40 * 24 * 60, null]][$model->asks($next)];
        $is['asked again'] = [asked_after($id, $early), $due === null ? null : asked_after($id, $due)];
        $should['asked again'] = [false, $due === null ? null : true];

        return array_filter(array_map(fn ($a, $b, $what) => $a === $b ? null : "{$what}: ".json_encode($a).' should be '.json_encode($b), $is, $should, array_keys($is)));
    };

    $steps = 0;
    $wrong = [];
    $visit = function (string $at, string $path) use (&$visit, &$steps, &$wrong, $plan, $model, $id, $act, $compare, $told, $people): void {
        ['state' => $s, 'try' => $try, 'next' => $children] = $plan[$at];
        foreach (array_unique([...$try, ...array_keys($children)]) as $input) {
            [$next] = $model->step($s, $input);
            DB::beginTransaction();
            $differences = [];
            if ($input === 'deadline') {
                DB::table('refunds')->where('id', $id)->update(['resent_at' => now()->subHours(73)]);
            } elseif ($input === 'window') {
                DB::table('refunds')->where('id', $id)->update(['watch_until' => now()->subMinute()]);
            } elseif (! str_starts_with($input, 'provider:')) {
                $steps++;
                // Rule 9: a request waiting while the refund moves on by itself is withdrawn; otherwise it stays.
                $waiting = $s['status'] === 'FAILED' && preg_match('/^[a-z]/', $input) === 1 ? (string) Str::uuid7() : null;
                if ($waiting !== null) {
                    DB::table('refund_actions')->insert(['id' => $waiting, 'refund_id' => $id, 'action' => 'RESEND', 'reason' => 'Waiting', 'requested_by' => $people[0]->id, 'created_at' => now(), 'updated_at' => now()]);
                }
                $before = ['refund_review' => $told('refund_review'), 'refunded' => $told('refunded'), 'refund_failed' => $told('refund_failed')];
                $refused = $act($s, $input);
                if ($waiting !== null) {
                    $request = DB::table('refund_actions')->where('id', $waiting)->first();
                    $withdrawn = $request->status === 'REJECTED' && $request->decided_by === null && $request->decision_note !== null;
                    if ($withdrawn !== ($next['status'] !== 'FAILED')) {
                        $differences[] = "waiting request: {$request->status}";
                    }
                    DB::table('refund_actions')->where('id', $waiting)->update(['status' => 'REJECTED', 'decided_at' => now()]);
                }
                array_push($differences, ...$compare($s, $next, $input, $refused, $before));
            }
            $here = "{$path} > {$input}";
            if ($differences !== []) {
                $wrong[$model->row($s).($s['reason'] === null ? '' : " {$s['reason']}").' ['.implode(' ', $s['provider'])."] {$input} -> ".$model->row($next)] ??= implode('; ', $differences)."\n      path: {$here}";
            }
            if (isset($children[$input]) && preg_grep('/^(status|sent|on its way|handled|number|followed|postings):/', $differences) === []) {
                $visit($children[$input], $here);
            }
            DB::rollBack();
        }
    };
    $visit((string) array_key_first($plan), $kind);

    return [$steps, $wrong];
}

it('does what the state model says in every state, for every answer (refund-state-model.md)', function (string $kind, int $most, int $breaches, int $atLeast) {
    $started = microtime(true);
    [$steps, $wrong] = walk_refund($this, $kind, $most, $breaches);
    if (getenv('REFUND_MODEL_COUNTS')) {
        fwrite(STDERR, sprintf("\n%s: %d steps, %d wrong, %.1f s\n", $kind, $steps, count($wrong), microtime(true) - $started));
    }

    expect(array_map(fn (string $step, string $why) => "{$step}\n      {$why}", array_keys($wrong), $wrong))->toBe([])->and($steps)->toBeGreaterThan($atLeast);
})->with([
    'set aside, two submissions' => [RefundStateModel::SET_ASIDE, 2, 1, 500],
    'system, two submissions' => [RefundStateModel::SYSTEM, 2, 1, 500],
    'cancellation, two submissions, with the doctor\'s share and commission' => [RefundStateModel::CANCELLATION, 2, 1, 500],
]);

it('does what the state model says for an entry without a usable amount', function () {
    $people = [admin_session(Role::FinanceOfficer)[0], admin_session(Role::FinanceOfficer)[0]];
    $case = zero_entry($this->headers, $this->slots[0]);
    $id = $case['refund'];
    $officers = User::query()->permission('refunds.approve')->count();
    $rows = [];
    $before = null;
    $counts = fn (): array => [finance_notices(), checked_notices(), DB::table('notifications')->where('type', 'payments.under_review')->count()];
    $provider = fn (PaymentStatus $status, int $amount, string $currency) => fake_gateway()->settle(provider_id($case['payment']), $status, $amount, $currency);
    $moves = function (array $m) use ($case, $id, $people, $provider, $counts, &$before): array {
        if ($m['booked']) {
            return [];
        }
        $moves = [];
        foreach (['0' => [PaymentStatus::Paid, 0, '', null], 'expired' => [PaymentStatus::Expired, 500, '', null], '500' => [PaymentStatus::Paid, 500, '', '500'],
            '900' => [PaymentStatus::Paid, 900, '', '900'], 'usable' => [PaymentStatus::Paid, 500, 'PHP', '500 PHP'], 'refunded' => [PaymentStatus::Refunded, 700, '', false]] as $name => [$status, $amount, $currency, $named]) {
            $moves["names {$name}"] = [function () use ($m, $case, $provider, $status, $amount, $currency, $counts, &$before) {
                $before = [$counts(), $m['named']];
                $provider($status, $amount, $currency);
                app(PaymentSettlement::class)->recordLateAmount($case['payment']);
            }, $named === false ? $m : RefundStateModel::entryNames($m, $named)];
        }
        foreach (RefundStateModel::entry($m)[3] as $action) {
            $moves[$action] = [function () use ($id, $people, $action, $m, $provider, $counts, &$before) {
                $before = [$counts(), $m['named']];
                // The provider says what we have on record, so that only the action moves anything.
                $provider(PaymentStatus::Paid, (int) $m['named'], str_ends_with((string) $m['named'], 'PHP') ? 'PHP' : '');
                two_people($people, $id, $action);
            }, RefundStateModel::entryAct($m, $action)];
        }

        return $moves;
    };
    $check = function (array $m, stdClass $was, string $path) use ($id, $officers, $counts, &$rows, &$before) {
        [$label, $status, $reason, $actions, $outside] = RefundStateModel::entry($m);
        $rows[$label] = true;
        $refund = Refund::query()->findOrFail($id);
        // Finance hears of every amount that is newly named, or taken back, while the entry waits for them.
        [$told, $previous] = $before;
        $named = $previous !== $m['named'];
        expect([$refund->status, $refund->review_reason, $refund->needs_review_at !== null, FinanceActions::possible($refund), $refund->outsideBooks()['amount'] ?? null, refund_postings()])
            ->toBe([$status, $reason, $reason !== null, $actions, $outside === null ? null : (int) $outside, 0], $path)
            ->and($refund->amount)->toBe($m['booked'] ? 500 : 0, $path)
            ->and(ledger_net())->toEqual($m['booked'] ? ['GATEWAY_CLEARING PHP' => 500, 'ADJUSTMENT PHP' => -500] : [], $path)
            ->and($refund->decidable())->toBe($m['booked'], $path)
            ->and(array_map(fn (int $now, int $then) => $now - $then, $counts(), $told))
            ->toBe([$named && $reason !== null ? $officers : 0, $was->status !== 'CLOSED' && $status === 'CLOSED' ? 1 : 0, $m['booked'] ? 1 : 0], $path);
    };

    $steps = walk_states($case, RefundStateModel::entryStart(), $moves, $check);
    ksort($rows);

    expect(array_keys($rows))->toBe(['Z1', 'Z2', 'Z3', 'Z4', 'Z5', 'Z6', 'Z7'])->and($steps)->toBeGreaterThan(50);
});

it('books one return and offers the rest when both refused returns arrive after all (review 6P-9 M-1)', function (bool $onTheirWayFirst) {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'FAILED');
    if ($onTheirWayFirst) {
        provider_answers($case, 1, 'PENDING');
        provider_answers($case, 2, 'PENDING');
        $this->travel(61)->minutes();
        app(ReconcilePayments::class)->handle();
        expect(refund_row($case['refund']))->status->toBe('PROCESSING')->review_reason->toBe('RETURNED_TWICE');
    }
    provider_answers($case, 1, 'SUCCEEDED');
    provider_answers($case, 2, 'SUCCEEDED');
    $this->travel(61)->minutes();
    app(ReconcilePayments::class)->handle();

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->review_reason->toBe('RETURNED_TWICE')->and(refund_postings())->toBe(1);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to(finance(), $case['refund'])->assertOk()->assertJsonPath('data.needs_review_at', null)->assertJsonPath('data.outside_books.amount', 100);
    expect(ledger_net())->toBe([])->and(refund_postings())->toBe(1);
})->with(['at once' => false, 'on their way first' => true]);

it('puts an older reason back when the second return is refused or handled (review 6P-9 m-2)', function (string $end) {
    $paid = paid_out_booking($this);
    $refund = requested_refund($paid['payment'], $this->patient->id);
    // FIXTURE: a refund in flight for money that is partly in a payout, submitted twice.
    DB::table('refunds')->where('id', $refund)->update(['amount' => 65000, 'status' => 'PROCESSING', 'approved_by' => (string) DB::table('users')->where('id', '<>', $this->patient->id)->value('id'), 'approved_at' => now()]);
    app(SystemRefunds::class)->send($refund);
    expect(refund_row($refund)->review_reason)->toBe('DOCTOR_PAYABLE_NEGATIVE');
    DB::table('refunds')->where('id', $refund)->update(['send_attempt' => 2, 'followed_attempt' => 1]);
    $case = [...$paid, 'refund' => $refund];
    fake_gateway()->refundPayment(provider_id($paid['payment']), "{$refund}-2", 65000, 'PHP');
    provider_answers($case, 2, $end === 'refused' ? 'PENDING' : 'SUCCEEDED');
    app(SystemRefunds::class)->send($refund);
    expect(refund_row($refund)->review_reason)->toBe('RETURNED_TWICE');

    if ($end === 'refused') {
        provider_answers($case, 2, 'FAILED');
        app(SystemRefunds::class)->send($refund);
    } else {
        ask(finance(), $refund, 'HANDLED_OUTSIDE', outside_fields())->assertOk();
        answer_to(finance(), $refund)->assertOk();
    }

    expect(refund_row($refund))->review_reason->toBe('DOCTOR_PAYABLE_NEGATIVE')->needs_review_at->not->toBeNull();
})->with(['refused', 'handled']);

it('keeps the deadline of the return it follows when an older one shows up and is refused (review 6P-9 m-2)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'PENDING');
    $this->travel(5)->days();
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund'])->review_reason)->toBe('UNCONFIRMED');

    provider_answers($case, 1, 'PENDING');
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund'])->review_reason)->toBe('RETURNED_TWICE');
    provider_answers($case, 1, 'FAILED');
    app(SystemRefunds::class)->send($case['refund']);

    expect(refund_row($case['refund']))->status->toBe('PROCESSING')->followed_attempt->toBe(2)->review_reason->toBe('UNCONFIRMED');
});

it('answers amount_changed when the provider takes the named amount back, and then lets the entry be closed (review 6P-9 m-3)', function (PaymentStatus $status, int $amount, bool $seenFirst) {
    $case = named_entry($this->headers, $this->slots[0]);
    [$maker, $checker] = [finance(), finance()];
    ask($maker, $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    fake_gateway()->settle(provider_id($case['payment']), $status, $amount, '');
    if ($seenFirst) {
        app(PaymentSettlement::class)->recordLateAmount($case['payment']);
    }

    answer_to($checker, $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'amount_changed');
    expect(refund_row($case['refund']))->status->toBe('REQUESTED')->handled_amount->toBeNull()->reported_amount->toBeNull();

    answer_to($checker, $case['refund'], null, 'reject')->assertOk()->assertJsonPath('data.available_actions', ['CLOSE']);
    ask($maker, $case['refund'], 'CLOSE')->assertOk();
    answer_to($checker, $case['refund'])->assertOk()->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.outside_books', null);
})->with(['an amount of 0' => [PaymentStatus::Paid, 0, false], 'no longer paid' => [PaymentStatus::Cancelled, 500, false], 'seen before the approval' => [PaymentStatus::Paid, 0, true]]);

it('gives refused refunds from before the reasons theirs (review 6P-9 n-2)', function () {
    $case = refused_return($this->headers, $this->slots[0], finance());
    DB::table('refunds')->where('id', $case['refund'])->update(['review_reason' => null]);

    (require database_path('migrations/2027_01_08_060000_give_every_refused_refund_a_reason.php'))->up();

    expect(refund_row($case['refund']))->review_reason->toBe('REFUSED')->needs_review_at->not->toBeNull();
});

it('withdraws a waiting request when the provider has the refund after all, and says so to the approver (review 6P-9 n-3)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'FAILED');
    ask(finance(), $case['refund'], 'RESEND')->assertOk();
    provider_answers($case, 1, 'PENDING');
    app(SystemRefunds::class)->send($case['refund']);

    $answer = answer_to(finance(), $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    expect($answer->json('message'))->toContain('The system withdrew this request')
        ->and(DB::table('refund_actions')->where('refund_id', $case['refund'])->where('status', 'PENDING')->count())->toBe(0);
});

/* Review 6P-10. Refunds left FAILED with returns by older code are repaired by migration 2027_01_09_060000 (proof in the recap of 6P-11). */

/** @return array{0: array<string, string>, 1: ScriptedRefundProvider} an approved refund of this kind, not sent yet, at a provider the test controls */
function at_scripted_provider(object $test, string $kind): array
{
    $case = unsent_refund($test, $kind)['case'];
    $provider = new ScriptedRefundProvider(fake_gateway());
    app()->instance(PaymentGatewayInterface::class, $provider);

    return [$case, $provider];
}

/** Reconciliation runs, and so do the checks it asks for. */
function reconcile_refunds(string $refundId): void
{
    Queue::fake();
    (new UniqueLock(Cache::store()))->release(new ProcessRefund($refundId));
    app(ReconcilePayments::class)->handle();
    Queue::pushed(ProcessRefund::class, fn (ProcessRefund $job) => $job->refundId === $refundId)->each(fn (ProcessRefund $job) => app()->call([$job, 'handle']));
}

it('books a refund that was refused once and sent after all, whatever its kind (review 6P-10 M-1)', function (string $kind) {
    [$case, $provider] = at_scripted_provider($this, $kind);
    $provider->takes = 'FAILED';
    app(SystemRefunds::class)->send($case['refund']);
    expect(refund_row($case['refund']))->status->toBe('FAILED')->watch_until->not->toBeNull();
    $provider->submitted = [];

    $this->travel(40)->days(); // after the 30 days too: the money is still owed
    reconcile_refunds($case['refund']);
    expect(refund_row($case['refund']))->status->toBe('FAILED');
    $provider->held[$case['refund']] = 'SUCCEEDED';
    $this->travel(25)->hours();
    reconcile_refunds($case['refund']);

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->needs_review_at->toBeNull()
        ->and(refund_postings())->toBe(1)->and(ledger_net())->toBe([])->and($provider->submitted)->toBe([]);
})->with([RefundStateModel::CANCELLATION, RefundStateModel::SYSTEM, RefundStateModel::SET_ASIDE]);

it('asks a provider that was away past the deadline before anything else, and submits only as D-10a allows (review 6P-10 M-2)', function (string $kind, string $away, bool $resent) {
    [$case, $provider] = at_scripted_provider($this, $kind);
    $id = $case['refund'];
    if ($resent) {
        proof_store();
        $provider->takes = 'FAILED';
        app(SystemRefunds::class)->send($id);
        two_people([admin_session(Role::FinanceOfficer)[0], admin_session(Role::FinanceOfficer)[0]], $id, 'RESEND');
        $provider->takes = 'SUCCEEDED';
        $provider->submitted = [];
    }
    $provider->link = $away;
    rescue(fn () => app(SystemRefunds::class)->send($id), report: false);
    $this->travel(73)->hours();
    reconcile_refunds($id);
    expect(refund_row($id))->status->toBe('PROCESSING')->review_reason->toBe($away === 'down' ? 'UNCONFIRMED' : 'PROVIDER_NOT_CONFIGURED');

    // An exception is not "never received", however often it comes.
    $this->travel(25)->hours();
    reconcile_refunds($id);
    expect($provider->submitted)->toBe([]);
    $provider->link = 'up';
    foreach (range(1, 3) as $day) {
        $this->travel(25)->hours();
        reconcile_refunds($id);
    }

    if ((new RefundStateModel)->resubmitFlagged) {
        expect(refund_row($id))->status->toBe('SUCCEEDED')->needs_review_at->toBeNull()->and($provider->submitted)->toBe([$resent ? "{$id}-2" : $id])
            ->and(refund_postings())->toBe(1)->and(ledger_net())->toBe([]);
    } else {
        expect(refund_row($id))->status->toBe('PROCESSING')->needs_review_at->not->toBeNull()->and($provider->submitted)->toBe([])->and(refund_postings())->toBe(0);
    }
})->with([
    'system, unreachable' => [RefundStateModel::SYSTEM, 'down', false],
    'set aside, unreachable' => [RefundStateModel::SET_ASIDE, 'down', false],
    'sent again, unreachable' => [RefundStateModel::SET_ASIDE, 'down', true],
    'system, not configured' => [RefundStateModel::SYSTEM, 'changed', false],
]);

it('never submits a refund the provider had accepted, also when it no longer knows it (review 6P-10 G-1)', function () {
    [$case, $provider] = at_scripted_provider($this, RefundStateModel::SYSTEM);
    $provider->takes = 'PENDING';
    app(SystemRefunds::class)->send($case['refund']);
    $provider->held = $provider->submitted = [];
    $this->travel(3)->minutes();
    reconcile_refunds($case['refund']);
    $this->travel(73)->hours();
    reconcile_refunds($case['refund']);

    expect(refund_row($case['refund']))->status->toBe('PROCESSING')->returns_pending->toBe(0b10)->review_reason->toBe('UNCONFIRMED')
        ->and($provider->submitted)->toBe([])->and(refund_postings())->toBe(0);
});

it('asks nothing about a refund that waits for a person or was turned down', function (string $decision) {
    $case = mismatched($this->headers, $this->slots[0]);
    if ($decision === 'reject') {
        decide(finance(), $case['refund'], 'reject')->assertOk();
    }
    $this->travel(40)->days();
    $before = refund_row($case['refund']);
    app(SystemRefunds::class)->send($case['refund']);
    Queue::fake();
    app(ReconcilePayments::class)->handle();

    Queue::assertNotPushed(ProcessRefund::class);
    expect(refund_row($case['refund']))->toEqual($before)->and(fake_gateway()->refundsOf(provider_id($case['payment'])))->toBe([]);
})->with(['none', 'reject']);

it('puts every checked refund at the back of the queue, also one that cannot move (review 6P-10 G-2, G-3)', function (string $state) {
    $paid = paid_out_booking($this);
    $refund = approved_admin_refund($paid['payment'], 1000, 'SERVICE_ISSUE');
    if ($state !== 'held back') {
        // FIXTURE: refused, or settled and still watched, at a provider that is no longer the configured one.
        DB::table('refunds')->where('id', $refund)->update(['status' => $state, 'needs_review_at' => $state === 'FAILED' ? now() : null, 'review_reason' => $state === 'FAILED' ? 'REFUSED' : null, 'watch_until' => now()->addDays(30)]);
        $provider = new ScriptedRefundProvider(fake_gateway());
        $provider->link = 'changed';
        app()->instance(PaymentGatewayInterface::class, $provider);
    }
    DB::table('refunds')->where('id', $refund)->update(['updated_at' => now()->subDays(2)]);

    app(SystemRefunds::class)->send($refund);

    expect(CarbonImmutable::parse(refund_row($refund)->updated_at)->equalTo(now()->startOfSecond()))->toBeTrue()
        ->and(refund_row($refund)->status)->toBe($state === 'held back' ? 'APPROVED' : $state);
})->with(['held back', 'FAILED', 'SUCCEEDED']);

it('asks about refunds with one query, those held back last (review 6P-10)', function () {
    $paid = paid_out_booking($this);
    $held = approved_admin_refund($paid['payment'], 1000, 'SERVICE_ISSUE');
    app(SystemRefunds::class)->send($held);
    $other = approved_admin_refund($paid['payment'], 1000, 'ADMIN');
    DB::table('refunds')->where('id', $held)->update(['updated_at' => now()->subDays(3)]);
    DB::table('refunds')->where('id', $other)->update(['updated_at' => now()->subMinutes(3)]);
    Queue::fake();
    DB::enableQueryLog();
    app(ReconcilePayments::class)->handle();
    $queries = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'from "refunds"'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)->and(Queue::pushed(ProcessRefund::class)->map(fn (ProcessRefund $job) => $job->refundId)->all())->toBe([$other, $held]);
});

it('offers no thirty-first submission, because it does not fit the counts (review 6P-10 G-5)', function () {
    $case = refused_return($this->headers, $this->slots[0], finance());
    DB::table('refunds')->where('id', $case['refund'])->update(['send_attempt' => 30, 'followed_attempt' => 30]);

    expect(listed_refund(finance()))->toMatchArray(['available_actions' => ['MANUAL_RETURN']]);
    ask(finance(), $case['refund'], 'RESEND')->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    DB::table('refunds')->where('id', $case['refund'])->update(['send_attempt' => 29, 'followed_attempt' => 29]);
    fake_gateway()->settleRefund(provider_id($case['payment']), "{$case['refund']}-30", 'SUCCEEDED');
    ask(finance(), $case['refund'], 'RESEND')->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->returns_seen->toBe(1 << 30)->and(ledger_net())->toBe([]);
});

it('tells the client how many returns are on their way (review 6P-10 M-3)', function () {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'SUCCEEDED');
    expect(listed_refund(finance(), 'status=SUCCEEDED')['returns_on_their_way'])->toBe(0);
    provider_answers($case, 1, 'PENDING');
    app(SystemRefunds::class)->send($case['refund']);

    expect(listed_refund(finance()))->toMatchArray(['returns_on_their_way' => 1, 'review_reason' => 'RETURNED_TWICE', 'available_actions' => []]);
});

it('clears the flag of a handled entry when the handled amount is named again, and withdraws what waited (review 6P-10 n-1, n-2)', function (bool $handled) {
    $case = named_entry($this->headers, $this->slots[0]);
    if ($handled) {
        ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
        answer_to(finance(), $case['refund'])->assertOk();
        names($case, 900);
    } else {
        names($case, 0);
        ask(finance(), $case['refund'], 'CLOSE')->assertOk();
        answer_to(finance(), $case['refund'])->assertOk();
        names($case, 500);
    }
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();

    names($case, $handled ? 500 : 0);

    expect(refund_row($case['refund']))->status->toBe('CLOSED')->needs_review_at->toBeNull()->review_reason->toBeNull();
    $answer = answer_to(finance(), $case['refund'])->assertStatus(409)->assertJsonPath('reason_code', 'not_applicable');
    expect($answer->json('message'))->toContain('The system withdrew this request')
        ->toContain($handled ? 'names the amount that was handled again' : 'no longer names an amount');
})->with(['handled at 500, then 900, then 500' => true, 'closed, then 500, then nothing' => false]);

it('keeps the handled amount on the audit record when nothing is named any more (review 6P-10 n-6)', function () {
    $case = named_entry($this->headers, $this->slots[0]);
    foreach ([500, 0] as $amount) {
        names($case, $amount);
        ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
        answer_to(finance(), $case['refund'])->assertOk();
    }
    $last = json_decode((string) DB::table('audit_logs')->where('action', 'refunds.action_approved')->latest('id')->value('changes'), true);

    expect($last)->toMatchArray(['reported_amount' => null, 'handled_amount' => 500, 'handled_currency' => '']);
});

it('settles the refunds that migration 2027_01_09_060000 opens again, whatever the provider says now (review 6P-10 m-1)', function (int $handled, string $now, ?string $reason) {
    $case = resent_return($this->headers, $this->slots[0], finance(), 'FAILED');
    // FIXTURE: both were once reported sent; the older code left it FAILED and the migration follows it again.
    DB::table('refunds')->where('id', $case['refund'])->update(['status' => 'PROCESSING', 'returns_seen' => 0b110, 'returns_handled' => $handled, 'needs_review_at' => null, 'review_reason' => null, 'resent_at' => now()]);
    provider_answers($case, 1, $now);
    provider_answers($case, 2, $now);
    $this->travel(3)->minutes();
    reconcile_refunds($case['refund']);

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->review_reason->toBe($reason)
        ->and(refund_postings())->toBe(1)->and(ledger_net())->toBe([])
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe(1);
})->with([
    'still sent' => [0, 'SUCCEEDED', 'RETURNED_TWICE'],
    'now called refused (contract C4)' => [0, 'FAILED', 'RETURNED_TWICE'],
    'already handled' => [0b110, 'SUCCEEDED', null],
]);

it('lets PostgreSQL refuse a FAILED refund that holds a return or that nobody knows of (review 6P-10 m-1)', function (array $columns) {
    $case = refused_return($this->headers, $this->slots[0], finance());

    expect(fn () => DB::transaction(fn () => DB::table('refunds')->where('id', $case['refund'])->update($columns)))->toThrow(QueryException::class, 'refunds_failed_check');
})->with(['sent' => [['returns_seen' => 2]], 'on its way' => [['returns_pending' => 2]], 'no flag' => [['needs_review_at' => null]]]);

/* O-1 (owner, 2026-12-24): a cancellation or system refund the provider refuses gets the two actions of set-aside money. */

/**
 * A booking cancelled and refunded in full, or by the clinic in part (10%), at 10% commission; the provider refused the approved refund.
 *
 * @return array{appointment: string, payment: string, refund: string}
 */
function refused_cancellation(object $test, ?int $percent = null): array
{
    set_platform_rate(1000);
    if ($percent === null) {
        $case = paid_then_cancelled($test->headers, $test->slots[0]);
    } else {
        $case = paid_with_percent($test->headers, $test->slots[0], $percent);
        cancel_it($test->managerHeaders, $case['appointment'], 'DOCTOR_UNAVAILABLE')->assertOk()->assertJsonPath('data.refund_eligibility', 'PARTIAL');
        $case['refund'] = (string) DB::table('refunds')->where('payment_id', $case['payment'])->value('id');
    }
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');
    decide(finance(), $case['refund'])->assertOk()->assertJsonPath('data.status', 'FAILED');

    return $case;
}

/** @return array{appointment: string, payment: string, refund: string} a system refund (money for a cancelled booking) that the provider refused */
function refused_system_refund(object $test): array
{
    $case = cancelled_with_open_payment($test->headers, $test->slots[0]);
    fake_gateway()->settleRefunds(provider_id($case['payment']), 'FAILED');
    gateway_says($case['payment'], PaymentStatus::Paid)->assertOk();
    $case['refund'] = (string) DB::table('refunds')->value('id');
    expect(refund_row($case['refund']))->status->toBe('FAILED')->approved_by->toBeNull();

    return $case;
}

/** @return list<string> the postings of one refund, "TYPE account direction amount", sorted */
function refund_lines(string $refundId): array
{
    return DB::table('financial_ledger as l')->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')->where('t.refund_id', $refundId)
        ->get(['t.transaction_type', 'l.account_type', 'l.direction', 'l.amount'])
        ->map(fn ($r) => "{$r->transaction_type} {$r->account_type} {$r->direction} {$r->amount}")->sort()->values()->all();
}

it('records a manual return of a refused cancellation refund: the doctor\'s share and the commission go back, and every posting balances', function (?int $percent, int $amount, int $commission, array $left) {
    proof_store();
    $case = refused_cancellation($this, $percent);
    expect(listed_refund(finance()))->toMatchArray(['available_actions' => ['RESEND', 'MANUAL_RETURN']])->and(refund_lines($case['refund']))->toBe([]);

    ask(finance(), $case['refund'], 'MANUAL_RETURN', manual_proof())->assertOk();
    answer_to(finance(), $case['refund'])->assertOk()->assertJsonPath('data.status', 'SUCCEEDED')->assertJsonPath('data.needs_review_at', null)->assertJsonPath('data.outside_books', null);

    expect(refund_lines($case['refund']))->toBe([
        "ADJUSTMENT DOCTOR_PAYABLE D {$amount}", "ADJUSTMENT REFUND_PAYABLE C {$amount}",
        "REFUND MANUAL_RETURN_CLEARING C {$amount}", "REFUND REFUND_PAYABLE D {$amount}",
        "REVERSAL DOCTOR_PAYABLE C {$commission}", "REVERSAL PLATFORM_COMMISSION D {$commission}",
    ])->and(ledger_net())->toEqual(['GATEWAY_CLEARING PHP' => 65000, 'MANUAL_RETURN_CLEARING PHP' => -$amount] + $left)
        ->and(ledger_total())->toBe(0)
        ->and((int) DB::table('payments')->value('refunded_amount'))->toBe($amount)
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe(1);
})->with([
    'full' => [null, 65000, 6500, []],
    'partial' => [10, 6500, 650, ['DOCTOR_PAYABLE PHP' => -52650, 'PLATFORM_COMMISSION PHP' => -5850]],
]);

it('sends a refused system refund again with two people, and books it once', function () {
    $case = refused_system_refund($this);
    fake_gateway()->settleRefund(provider_id($case['payment']), $case['refund'].'-2', 'SUCCEEDED');
    expect(listed_refund(finance()))->toMatchArray(['available_actions' => ['RESEND', 'MANUAL_RETURN']]);

    ask(finance(), $case['refund'], 'RESEND')->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    expect(refund_row($case['refund']))->status->toBe('SUCCEEDED')->send_attempt->toBe(2)->approved_by->toBeNull()->needs_review_at->toBeNull()
        ->and(refund_postings())->toBe(1)->and(ledger_net())->toBe([])
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe(1);
});

it('runs the payout guard before a cancellation refund goes back by hand or is sent again', function () {
    proof_store();
    $paid = paid_out_booking($this);
    $refund = requested_refund($paid['payment'], $this->patient->id);
    // FIXTURE: a refused cancellation refund for money that may be in a payout.
    DB::table('refunds')->where('id', $refund)->update(['status' => 'FAILED', 'approved_by' => (string) DB::table('users')->where('id', '<>', $this->patient->id)->value('id'), 'approved_at' => now(), 'needs_review_at' => now(), 'review_reason' => 'REFUSED']);
    // FIXTURE: a payout holds the money of a refund opened after it was created, not of one opened before.
    $holds = function (bool $yes) use ($paid, $refund) {
        $made = CarbonImmutable::parse(DB::table('doctor_payouts')->where('id', $paid['payout'])->value('created_at'));
        DB::table('refunds')->where('id', $refund)->update(['created_at' => $yes ? $made->addMinute() : $made->subMinute()]);
    };
    $holds(true);
    [$maker, $checker] = [finance(), finance()];

    ask($maker, $refund, 'MANUAL_RETURN', manual_proof())->assertStatus(409)->assertJsonPath('reason_code', 'doctor_already_paid');
    expect(DB::table('refund_actions')->count())->toBe(0)->and(Storage::disk((string) config('mediconnect.credentials.disk'))->allFiles("refund-proofs/{$refund}"))->toBe([]);

    $holds(false);
    ask($maker, $refund, 'MANUAL_RETURN', manual_proof())->assertOk();
    $holds(true); // a payout that holds it turns up between the request and the approval
    answer_to($checker, $refund)->assertStatus(409)->assertJsonPath('reason_code', 'doctor_already_paid');
    expect(refund_row($refund)->status)->toBe('FAILED')->and(refund_lines($refund))->toBe([]);
    answer_to($checker, $refund, null, 'reject')->assertOk();

    ask($maker, $refund, 'RESEND')->assertOk();
    answer_to($checker, $refund)->assertOk();
    expect(refund_row($refund))->status->toBe('APPROVED')->review_reason->toBe('DOCTOR_ALREADY_PAID')
        ->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([])->and(refund_lines($refund))->toBe([]);

    po('POST', "admin/payouts/{$paid['payout']}/cancel", $paid['maker'], ['reason' => 'Cancelled for the test', 'expected_status' => 'DRAFT'])->assertOk();
    $this->travel(3)->minutes();
    reconcile_refunds($refund);
    expect(refund_row($refund))->status->toBe('SUCCEEDED')->needs_review_at->toBeNull()->and(fake_gateway()->refundsOf(provider_id($paid['payment'])))->toBe([1000]);
});

it('needs two people, neither with a part in the money, for a refused cancellation or system refund', function (string $kind) {
    proof_store();
    $case = $kind === 'system' ? refused_system_refund($this) : refused_cancellation($this);
    $maker = finance();
    ask($maker, $case['refund'], 'MANUAL_RETURN', manual_proof())->assertOk();
    answer_to($maker, $case['refund'])->assertForbidden();

    // The other officer turns out to be the payer of this money.
    [$user, $payer] = admin_session(Role::FinanceOfficer);
    DB::table('payments')->where('id', $case['payment'])->update(['payer_user_id' => $user->id]);
    expect(listed_refund($payer))->toMatchArray(['available_actions' => []]);
    answer_to($payer, $case['refund'])->assertForbidden();
    ask($payer, $case['refund'], 'RESEND')->assertForbidden();
    answer_to($payer, $case['refund'], null, 'reject')->assertForbidden();

    expect(refund_row($case['refund'])->status)->toBe('FAILED')->and(refund_postings())->toBe(0);
})->with(['cancellation', 'system']);

it('offers nothing for a refused refund of another reason', function () {
    $case = refused_return($this->headers, $this->slots[0], finance());
    DB::table('refunds')->where('id', $case['refund'])->update(['reason_note' => null]);

    expect(listed_refund(finance()))->toMatchArray(['status' => 'FAILED', 'available_actions' => []]);
});

it('keeps one queued check for each refund, however often reconciliation runs (review 6P-11 m-2)', function () {
    $case = refused_return($this->headers, $this->slots[0], finance());
    DB::table('refunds')->where('id', $case['refund'])->update(['updated_at' => now()->subDays(2)]);
    Queue::fake();

    app(ReconcilePayments::class)->handle();
    app(ReconcilePayments::class)->handle();

    Queue::assertPushed(ProcessRefund::class, 1);
});

it('gives a refund sent again its own job while a check is running (review 6P-11 m-2)', function () {
    $case = refused_return($this->headers, $this->slots[0], finance());
    Queue::fake();
    ProcessRefund::dispatch($case['refund']);
    // A worker takes it: the lock ends where processing starts.
    (new UniqueLock(Cache::store()))->release(new ProcessRefund($case['refund']));

    ask(finance(), $case['refund'], 'RESEND')->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();

    Queue::assertPushed(ProcessRefund::class, 2);
    expect(new ProcessRefund($case['refund']))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and((new ProcessRefund($case['refund']))->uniqueFor)->toBeGreaterThan(0);
});

it('clears the flag an older version left on an entry whose handled amount the provider names (review 6P-11 n-1)', function () {
    $case = named_entry($this->headers, $this->slots[0]);
    ask(finance(), $case['refund'], 'HANDLED_OUTSIDE', outside_fields())->assertOk();
    answer_to(finance(), $case['refund'])->assertOk();
    // FIXTURE: flagged by older code, while the provider names the handled amount.
    DB::table('refunds')->where('id', $case['refund'])->update(['needs_review_at' => now(), 'review_reason' => 'REPORTED_AFTER_HANDLED']);

    names($case, 500);

    expect(refund_row($case['refund']))->needs_review_at->toBeNull()->review_reason->toBeNull();
});

/* Review 6P-12 n-1: a queue that cannot take the refund right after the commit must not turn a decision that counts into an error. */

it('answers the approval although the queue refuses the refund, and reconciliation sends it later', function () {
    $case = mismatched($this->headers, $this->slots[0]);
    $finance = finance();
    Exceptions::fake();
    $queue = RefusingQueue::install();
    // Redis away: neither the live hint to the patient nor the refund can be queued.
    $queue->refuse = [BroadcastEvent::class, ProcessRefund::class];

    decide($finance, $case['refund'])->assertOk()->assertJsonPath('data.status', 'APPROVED');

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The queue refused the job.');
    $queue->refuse = [];
    $this->travel(5)->minutes();
    app()->call([new ReconcilePayments, 'handle']);
    expect($queue->jobs())->toContain(ProcessRefund::class);
});

it('settles the payment although the queue refuses the refund that settling opens', function () {
    $case = cancelled_with_open_payment($this->headers, $this->slots[0]);
    fake_gateway()->settle(provider_id($case['payment']), PaymentStatus::Paid);
    Exceptions::fake();
    RefusingQueue::install()->refuse = [ProcessRefund::class];

    app(PaymentSettlement::class)->sync($case['payment'], ConfirmedVia::Webhook);

    expect(DB::table('refunds')->value('status'))->toBe('APPROVED');
    Exceptions::assertReportedCount(1);
});

it('keeps an approved resend although the queue refuses it', function () {
    $case = refused_cancellation($this);
    [$first, $second] = finance_pair();
    ask($first, $case['refund'], 'RESEND')->assertOk();
    Exceptions::fake();
    $queue = RefusingQueue::install();
    $queue->refuse = [ProcessRefund::class];

    answer_to($second, $case['refund'])->assertOk()->assertJsonPath('data.status', 'APPROVED');

    Exceptions::assertReportedCount(1);
});

/* The apps say why an unpaid booking cannot be paid, from the read that decides whether `pay` is offered. */

it('says why pay is not offered for a booking that waits for its payment', function (string $case, string $reason) {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    $headers = $this->headers;
    // Nothing is read before this: within one test the route keeps its controller, and so the gateway it was built with.
    match ($case) {
        'no gateway' => app()->instance(PaymentGatewayInterface::class, new DisabledPaymentGateway),
        'the hold ran out' => DB::table('appointment_slot_reservations')->update(['expires_at' => now()->subSecond()]),
        'money under review', 'money under review and the hold ran out' => (function () use ($id, $case) {
            $payment = pay($this->headers, $id)->assertCreated()->json('data.id');
            $provider = (string) DB::table('payments')->where('id', $payment)->value('provider_payment_id');
            fake_gateway()->settle($provider, PaymentStatus::Paid, 100);
            post_webhook(...fake_gateway()->webhook($provider, 'payment.paid', 'evt_review'))->assertOk();
            if ($case !== 'money under review') {
                DB::table('appointment_slot_reservations')->update(['expires_at' => now()->subSecond()]);
            }
        })->call($this),
        'the doctor reads' => $headers = $this->doctorHeaders,
    };

    pay_read($headers, "appointments/{$id}")->assertOk()->assertJsonPath('data.status', 'PENDING_PAYMENT')->assertJsonPath('data.pay_blocked_reason', $reason);
    expect(pay_actions($headers, $id))->not->toContain('pay');
})->with([
    ['no gateway', 'online_payment_unavailable'],
    ['the hold ran out', 'hold_expired'],
    ['money under review', 'payment_under_review'],
    // Never told to book again while the money is with Finance (review book13b B-2).
    ['money under review and the hold ran out', 'payment_under_review'],
    ['the doctor reads', 'not_the_payer'],
]);

it('refuses a payment of money under review as such, also after the hold ran out (review book13b B-2)', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    $payment = pay($this->headers, $id)->assertCreated()->json('data.id');
    $provider = (string) DB::table('payments')->where('id', $payment)->value('provider_payment_id');
    fake_gateway()->settle($provider, PaymentStatus::Paid, 100);
    post_webhook(...fake_gateway()->webhook($provider, 'payment.paid', 'evt_review'))->assertOk();
    DB::table('appointment_slot_reservations')->update(['expires_at' => now()->subSecond()]);
    app('auth')->forgetGuards();

    pay($this->headers, $id)->assertStatus(409)->assertJsonPath('reason_code', 'payment_under_review');
});

it('gives no such reason once the booking no longer waits for a payment', function () {
    $id = pay_booking($this->headers, $this->slots[0])['appointment'];
    expect(pay_read($this->headers, "appointments/{$id}")->assertOk()->json('data'))->not->toHaveKey('pay_blocked_reason')
        ->and(pay_actions($this->headers, $id))->toContain('pay');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'NO_LONGER_NEEDED'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    expect(pay_read($this->headers, "appointments/{$id}")->assertOk()->json('data'))->not->toHaveKey('pay_blocked_reason');
});
