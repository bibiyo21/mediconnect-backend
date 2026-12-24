<?php

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayRefund;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotAllowed;
use App\Modules\Payments\Exceptions\RefundNotDecidable;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use App\Modules\Payments\Jobs\ProcessPaymentWebhook;
use App\Modules\Payments\Jobs\ScanRefundProof;
use App\Modules\Payments\Services\FinanceActions;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Payments\Services\RefundDecisions;
use App\Modules\Payments\Services\SystemRefunds;
use App\Modules\Payouts\Exceptions\PayoutRefused;
use App\Modules\Payouts\Services\PayoutAccounts;
use App\Modules\Payouts\Services\PayoutOperations;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Exceptions\SlotBusy;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\MalwareScanner;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeMalwareScanner;
use Tests\Support\ScriptedRefundProvider;

/*
 * Payment races on real parallel database sessions with committed data (CLAUDE.md §28.4: scenarios 5 and 9, and payment against hold
 * expiry). Forked children inherit the fake gateway's state, which lives in the array cache.
 */

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'appointments.lock_timeout_ms' => 3000]);
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);

    $location = directory_clinic();
    $doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($doctor->id);

    $this->slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->first();
    $this->user = patient_account();
    $patient = (string) PatientProfile::query()->where('user_id', $this->user->id)->value('id');
    $this->hold = app(SlotHolds::class)->hold($this->slot->id, $patient, $this->user)['id'];
    $this->appointment = app(AppointmentBooking::class)->book($this->hold, $this->user)->id;
    expect(DB::table('appointments')->value('fee_amount'))->toBeGreaterThan(0);
    $this->payment = app(PaymentCheckout::class)->start($this->appointment, PaymentMethod::Gcash, $this->user, null);
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Paid);
});

afterEach(fn () => fresh_test_database());

function captured_once(): void
{
    expect(DB::table('payment_transactions')->where('transaction_type', 'PAYMENT_CAPTURE')->count())->toBe(1)
        ->and(DB::table('financial_ledger')->count())->toBe(2)
        ->and(DB::table('payments')->value('status'))->toBe('PAID')
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
}

it('captures once when the same webhook is processed twice at once (scenario 5)', function () {
    $id = $this->payment->id;
    $job = function () use ($id) {
        app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

        return true;
    };

    $results = wi_race([$job, $job]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok']);
    captured_once();
    expect(DB::table('appointment_status_history')->count())->toBe(2)
        ->and(DB::table('notifications')->where('type', 'appointments.confirmed')->count())->toBe(2);
});

it('captures once when two identical deliveries arrive together', function () {
    [$body, $signature] = fake_gateway()->webhook((string) $this->payment->provider_payment_id, 'payment.paid', 'evt_same');
    $deliver = fn () => post_webhook($body, $signature)->getStatusCode();

    $results = wi_race([$deliver, $deliver]);

    expect(array_column($results, 'ok'))->toBe([200, 200])
        ->and(DB::table('payment_webhooks')->count())->toBe(1);
});

it('leaves nothing half done when the worker dies mid-way, and the retry finishes (scenario 9)', function () {
    [$body, $signature] = fake_gateway()->webhook((string) $this->payment->provider_payment_id, 'payment.paid', 'evt_1');
    post_webhook($body, $signature)->assertOk(); // stored; the job is queued but not run
    $webhook = (string) DB::table('payment_webhooks')->value('id');
    $crash = true;
    DB::listen(function ($query) use (&$crash) {
        if ($crash && str_starts_with($query->sql, 'insert into "financial_ledger"')) {
            throw new RuntimeException('worker killed');
        }
    });
    $run = fn () => app()->call([new ProcessPaymentWebhook($webhook), 'handle']);

    expect($run)->toThrow(RuntimeException::class)
        ->and(DB::table('payments')->value('status'))->toBe('PENDING')
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('payment_transactions')->count())->toBe(0);

    $crash = false;
    $run();
    $run(); // delivered again after it finished
    captured_once();
});

it('confirms the paid booking whichever of payment and hold expiry runs first', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);
    $id = $this->payment->id;

    $results = wi_race([
        function () use ($id) {
            app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

            return true;
        },
        fn () => app(SlotHolds::class)->expireDue(),
    ]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok']);
    captured_once();
    expect(DB::table('doctor_availability_slots')->where('id', $this->slot->id)->value('status'))->toBe('BOOKED')
        ->and(DB::table('appointment_slot_reservations')->where('id', $this->hold)->value('status'))->toBeIn(['CONVERTED', 'EXPIRED'])
        ->and(DB::table('refunds')->count())->toBe(0);
});

it('gives the time to exactly one of a late payment and another patient', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);
    app(SlotHolds::class)->expireDue();
    $other = patient_account();
    $patientB = (string) PatientProfile::query()->where('user_id', $other->id)->value('id');
    $slot = $this->slot->id;
    $id = $this->payment->id;

    $results = wi_race([
        function () use ($id) {
            app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

            return true;
        },
        fn () => app(SlotHolds::class)->hold($slot, $patientB, User::findOrFail($other->id))['id'],
    ]);

    expect($results[0])->toHaveKey('ok');
    $confirmed = DB::table('appointments')->value('status') === 'CONFIRMED';
    $held = DB::table('appointment_slot_reservations')->where('patient_profile_id', $patientB)->where('status', 'ACTIVE')->exists();
    expect($confirmed xor $held)->toBeTrue()
        ->and(DB::table('payments')->value('status'))->toBeIn(['PAID', 'REFUNDED'])
        ->and(DB::table('refunds')->count())->toBe($confirmed ? 0 : 1);
    if ($confirmed) {
        expect($results[1]['error'] ?? 'ok')->toBeIn([SlotUnavailable::class, SlotBusy::class]);
    }
});

it('refunds exactly when the cancel wins against the capture (two sessions)', function () {
    $id = $this->payment->id;
    $appointment = $this->appointment;
    $userId = $this->user->id;

    $results = wi_race([
        function () use ($id) {
            app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

            return true;
        },
        fn () => app(AppointmentActions::class)->cancel($appointment, User::findOrFail($userId), CancellationReason::Other)->status,
    ]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(DB::table('appointments')->value('status'))->toBe('CANCELLED')
        ->and(DB::table('payments')->value('status'))->toBe('PAID');
    // Either order is legal; the history says which happened, and the money follows it.
    $confirmedFirst = DB::table('appointment_status_history')->where('to_status', 'CONFIRMED')->exists();
    expect(DB::table('refunds')->pluck('reason_code')->all())->toBe($confirmedFirst ? ['PATIENT_CANCELLATION'] : ['CAPTURE_ON_CANCELLED_BOOKING'])
        ->and(DB::table('financial_ledger')->where('direction', 'C')->value('account_type'))->toBe($confirmedFirst ? 'DOCTOR_PAYABLE' : 'REFUND_PAYABLE');
});

it('waits on the lock of an uncommitted cancel and then refunds', function () {
    $id = $this->payment->id;
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('appointment_slot_reservations')->where('appointment_id', $this->appointment)->lockForUpdate()->get();
    $second->table('appointments')->where('id', $this->appointment)->update(['status' => 'CANCELLED']);

    $results = wi_race_with_parent([function () use ($id) {
        app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

        return true;
    }], function () use ($second) {
        usleep(700_000); // the capture is now blocked on the cancel
        $second->commit();
    });

    expect(wi_outcomes($results))->toBe(['ok'])
        ->and($results[0]['elapsed'])->toBeGreaterThan(0.4)
        ->and(DB::table('appointments')->value('status'))->toBe('CANCELLED')
        ->and(DB::table('refunds')->get(['reason_code', 'status', 'amount'])->all())->toEqual([(object) ['reason_code' => 'CAPTURE_ON_CANCELLED_BOOKING', 'status' => 'APPROVED', 'amount' => $this->payment->amount]]);
});

it('opens one refund when two workers process the capture of a cancelled booking at once', function () {
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    $id = $this->payment->id;
    $job = function () use ($id) {
        app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

        return true;
    };

    expect(wi_outcomes(wi_race([$job, $job])))->toBe(['ok', 'ok'])
        ->and(DB::table('refunds')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->count())->toBe(1);
});

it('applies exactly one of two decisions made on a refund at once', function (string $second) {
    app(PaymentSettlement::class)->sync($this->payment->id, ConfirmedVia::Webhook);
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    $refund = (string) DB::table('refunds')->value('id');
    $decision = function (string $how, User $staff) use ($refund) {
        return function () use ($how, $staff, $refund) {
            try {
                app(RefundDecisions::class)->{$how}($refund, $staff, 'Checked the cancellation');

                return true;
            } catch (RefundNotDecidable) {
                return false;
            }
        };
    };

    $results = wi_race([$decision('approve', account(Role::FinanceOfficer)), $decision($second, account(Role::FinanceOfficer))]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(DB::table('refunds')->count())->toBe(1)
        ->and(DB::table('audit_logs')->whereIn('action', ['refunds.approved', 'refunds.rejected'])->count())->toBe(1)
        ->and(DB::table('refunds')->value('status'))->toBeIn($second === 'approve' ? ['APPROVED'] : ['APPROVED', 'REJECTED']);
})->with(['approve', 'reject']);

it('returns a wrong amount once when two officers approve at the same moment (D-10d)', function () {
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Paid, 100);
    app(PaymentSettlement::class)->sync($this->payment->id, ConfirmedVia::Webhook);
    $refund = (string) DB::table('refunds')->value('id');
    $approve = function (User $staff) use ($refund) {
        return function () use ($staff, $refund) {
            try {
                app(RefundDecisions::class)->approve($refund, $staff, 'Checked the amount');

                return true;
            } catch (RefundNotDecidable) {
                return false;
            }
        };
    };

    $results = wi_race([$approve(account(Role::FinanceOfficer)), $approve(account(Role::FinanceOfficer))]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(array_values(array_filter(array_column($results, 'ok'))))->toBe([true])
        ->and(DB::table('audit_logs')->where('action', 'refunds.approved')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->whereNotNull('refund_id')->count())->toBe(1);
});

it('records a resend approved by two officers once, and sends once (D-10f)', function () {
    $pid = (string) $this->payment->provider_payment_id;
    fake_gateway()->settle($pid, PaymentStatus::Paid, 100);
    app(PaymentSettlement::class)->sync($this->payment->id, ConfirmedVia::Webhook);
    $refund = (string) DB::table('refunds')->value('id');
    fake_gateway()->settleRefund($pid, $refund, 'FAILED');
    [$asker, $first, $second] = [account(Role::FinanceOfficer), account(Role::FinanceOfficer), account(Role::FinanceOfficer)];
    app(RefundDecisions::class)->approve($refund, $asker, 'Checked the amount');
    app(SystemRefunds::class)->send($refund);
    app(FinanceActions::class)->request($refund, $asker, ['action' => 'RESEND', 'reason' => 'Try the provider again'], null);
    $action = (string) DB::table('refund_actions')->value('id');
    $approve = function (User $staff) use ($refund, $action) {
        return function () use ($staff, $refund, $action) {
            try {
                app(FinanceActions::class)->approve($refund, $action, $staff, 'Agreed');

                return true;
            } catch (RefundNotDecidable) {
                return false;
            }
        };
    };

    $results = wi_race([$approve($first), $approve($second)]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(array_values(array_filter(array_column($results, 'ok'))))->toBe([true])
        ->and(DB::table('refunds')->value('send_attempt'))->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'refunds.action_approved')->count())->toBe(1);
});

it('submits and books one return when two checks both hear that it was never received (review 6P-10, 6P-11 m-1)', function (string $answer, string $status, int $sent, int $pending) {
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    app(PaymentSettlement::class)->sync($this->payment->id, ConfirmedVia::Webhook);
    $id = (string) DB::table('refunds')->value('id');
    // What the provider holds lives in a file, as it must be the same for both sessions; it honours the reference (contract C3).
    $file = (string) tempnam(sys_get_temp_dir(), 'refund');
    $check = function () use ($id, $file, $answer) {
        $provider = new class(fake_gateway(), $file, $answer) extends ScriptedRefundProvider
        {
            public function __construct(FakePaymentGateway $payments, private readonly string $file, private readonly string $answer)
            {
                parent::__construct($payments);
            }

            public function refundStatus(string $providerPaymentId, string $refundReference): ?GatewayRefund
            {
                $known = str_contains((string) file_get_contents($this->file), "held {$refundReference}\n");
                file_put_contents($this->file, $known ? "known\n" : "never\n", FILE_APPEND | LOCK_EX);
                // Neither goes on before both were told "never received".
                for ($i = 0; ! $known && $i < 300 && substr_count((string) file_get_contents($this->file), "never\n") < 2; $i++) {
                    usleep(10_000);
                }

                return $known ? new GatewayRefund('ref_1', $this->answer) : null;
            }

            public function refundPayment(string $providerPaymentId, string $refundReference, int $amount, string $currency): GatewayRefund
            {
                file_put_contents($this->file, "held {$refundReference}\n", FILE_APPEND | LOCK_EX);

                return new GatewayRefund('ref_1', $this->answer);
            }
        };
        app()->instance(PaymentGatewayInterface::class, $provider);
        app(SystemRefunds::class)->send($id);

        return true;
    };

    $results = wi_race([$check, $check]);
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    unlink($file);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(array_count_values($lines))->toBe(['never' => 2, "held {$id}" => 2]) // two submissions, one reference: one refund there
        ->and(DB::table('refunds')->first(['status', 'returns_seen', 'returns_pending', 'send_attempt']))->toEqual((object) ['status' => $status, 'returns_seen' => $sent, 'returns_pending' => $pending, 'send_attempt' => 1])
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REFUND')->count())->toBe($status === 'SUCCEEDED' ? 1 : 0)
        ->and(DB::table('notifications')->where('type', 'payments.refunded')->count())->toBe($status === 'SUCCEEDED' ? 1 : 0)
        ->and(DB::table('notifications')->where('type', 'payments.refund_failed')->count())->toBe($status === 'FAILED' ? 1 : 0);
})->with(['sent' => ['SUCCEEDED', 'SUCCEEDED', 2, 0], 'on its way' => ['PENDING', 'PROCESSING', 0, 2], 'refused' => ['FAILED', 'FAILED', 0, 0]]);

it('keeps the money when the provider takes it after confirming a cancel to another worker', function () {
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Pending);
    $id = $this->payment->id;
    $provider = (string) $this->payment->provider_payment_id;
    $userId = $this->user->id;

    $results = wi_race([
        // This worker's gateway has taken the money; the other worker's gateway still says unpaid and confirms the cancel.
        function () use ($id, $provider) {
            fake_gateway()->settle($provider, PaymentStatus::Paid);
            app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

            return true;
        },
        function () use ($id, $userId) {
            try {
                app(PaymentCheckout::class)->cancel($id, User::findOrFail($userId));

                return 'cancelled';
            } catch (PaymentNotAllowed $e) {
                return $e->getMessage();
            }
        },
    ]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok']);
    // Either side can win. The money is booked once either way; the cancel mark on the payment says who was first (D-10c).
    if (DB::table('payments')->value('payer_cancel_requested_at') === null) {
        captured_once();
        expect(DB::table('refunds')->count())->toBe(0);

        return;
    }
    // The cancel was asked before the money was booked: the visit is not confirmed and the whole amount goes back.
    expect(DB::table('payment_transactions')->where('transaction_type', 'PAYMENT_CAPTURE')->count())->toBe(1)
        ->and(DB::table('financial_ledger')->count())->toBe(2)
        ->and(DB::table('payments')->value('status'))->toBe('PAID')
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT')
        ->and(DB::table('refunds')->get(['reason_code', 'status', 'amount'])->map(fn (object $r) => (array) $r)->all())
        ->toBe([['reason_code' => 'PAYMENT_CANCELLED_BY_PAYER', 'status' => 'APPROVED', 'amount' => DB::table('payments')->value('amount')]]);
});

it('leaves at most one open payment when a cancel and a retry run at once', function (PaymentMethod $retry) {
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Pending);
    $id = $this->payment->id;
    $appointment = $this->appointment;
    $userId = $this->user->id;

    $results = wi_race([
        fn () => app(PaymentCheckout::class)->cancel($id, User::findOrFail($userId))->status->value,
        function () use ($appointment, $retry, $userId) {
            try {
                return app(PaymentCheckout::class)->start($appointment, $retry, User::findOrFail($userId), null)->id;
            } catch (PaymentNotAllowed $e) {
                return $e->getMessage();
            }
        },
    ]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(DB::table('payments')->where('id', $id)->value('status'))->toBe('CANCELLED')
        ->and(DB::table('payments')->whereIn('status', PaymentStatus::open())->count())->toBeLessThanOrEqual(1)
        ->and(DB::table('financial_ledger')->count())->toBe(0);
})->with(['same method' => PaymentMethod::Gcash, 'another method' => PaymentMethod::Maya]);

it('confirms once and queues the other charge when two payments of one hold are both paid at once', function () {
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Pending);
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Failed); // closed, but not by the payer
    app(PaymentSettlement::class)->sync($this->payment->id, ConfirmedVia::Webhook);
    $second = app(PaymentCheckout::class)->start($this->appointment, PaymentMethod::Maya, $this->user, null);
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Paid);
    fake_gateway()->settle((string) $second->provider_payment_id, PaymentStatus::Paid);
    $sync = fn (string $id) => function () use ($id) {
        app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

        return true;
    };

    expect(wi_outcomes(wi_race([$sync($this->payment->id), $sync($second->id)])))->toBe(['ok', 'ok'])
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('payments')->where('status', 'PAID')->count())->toBe(2)
        ->and(DB::table('refunds')->get(['reason_note', 'status'])->all())->toEqual([(object) ['reason_note' => 'DUPLICATE_PAYMENT', 'status' => 'REQUESTED']])
        ->and(DB::table('appointment_status_history')->where('to_status', 'CONFIRMED')->count())->toBe(1);
});

it('keeps one outcome when the payer cancels while the money is being captured (D-10c)', function () {
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Pending);
    $id = $this->payment->id;
    $provider = (string) $this->payment->provider_payment_id;
    $userId = $this->user->id;

    $results = wi_race([
        function () use ($id, $provider) {
            fake_gateway()->settle($provider, PaymentStatus::Paid);
            app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

            return true;
        },
        fn () => app(PaymentCheckout::class)->cancel($id, User::findOrFail($userId))->status->value,
    ]);

    expect($results[0])->toHaveKey('ok')
        ->and($results[1]['error'] ?? 'ok')->toBeIn(['ok', PaymentNotAllowed::class])
        ->and(DB::table('payment_transactions')->where('transaction_type', 'PAYMENT_CAPTURE')->count())->toBeLessThanOrEqual(1);
    // Paid and confirmed, or given up: never both, never money kept for a booking that was not confirmed.
    $payment = DB::table('payments')->first(['status', 'paid_at']);
    $confirmed = DB::table('appointments')->value('status') === 'CONFIRMED';
    if ($confirmed) {
        expect($payment->status)->toBe('PAID')->and(DB::table('refunds')->count())->toBe(0);
    } elseif ($payment->paid_at !== null) {
        expect(DB::table('refunds')->pluck('reason_code')->all())->toBe(['PAYMENT_CANCELLED_BY_PAYER']);
    }
});

/**
 * A cancellation refund the provider refused, with a MANUAL_RETURN request whose proof is clean, waiting for a second person.
 *
 * @return array{0: string, 1: string} refund id, request id
 */
function manual_return_waiting(string $paymentId, string $providerPaymentId, string $appointmentId, User $patient): array
{
    Storage::fake((string) config('mediconnect.credentials.disk'));
    app()->instance(MalwareScanner::class, new FakeMalwareScanner);
    app(PaymentSettlement::class)->sync($paymentId, ConfirmedVia::Webhook);
    app(AppointmentActions::class)->cancel($appointmentId, $patient, CancellationReason::Other);
    $refund = (string) DB::table('refunds')->value('id');
    fake_gateway()->settleRefund($providerPaymentId, $refund, 'FAILED');
    app(RefundDecisions::class)->approve($refund, account(Role::FinanceOfficer), 'Checked the cancellation');
    app(SystemRefunds::class)->send($refund);
    app(FinanceActions::class)->request($refund, account(Role::FinanceOfficer), ['action' => 'MANUAL_RETURN', 'reason' => 'Returned by bank transfer', 'method' => 'BANK_TRANSFER', 'reference' => 'SYN-TRF-001', 'returned_on' => now('Asia/Manila')->toDateString()],
        UploadedFile::fake()->createWithContent('slip.pdf', '%PDF-1.4 synthetic transfer slip'));
    $action = (string) DB::table('refund_actions')->value('id');
    app()->call([new ScanRefundProof($action), 'handle']);
    expect(DB::table('refunds')->value('status'))->toBe('FAILED')->and(DB::table('refund_actions')->value('proof_scan_status'))->toBe('CLEAN');

    return [$refund, $action];
}

/** True when this officer's approval counted. */
function approve_return(string $refundId, string $actionId): Closure
{
    $staff = account(Role::FinanceOfficer);

    return function () use ($refundId, $actionId, $staff) {
        try {
            app(FinanceActions::class)->approve($refundId, $actionId, $staff, 'Agreed');

            return true;
        } catch (RefundNotDecidable) {
            return false;
        }
    };
}

/** The money went back once and the doctor's share was released once. */
function returned_once(): void
{
    expect(DB::table('refunds')->value('status'))->toBe('SUCCEEDED')
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REFUND')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->where('transaction_type', 'ADJUSTMENT')->count())->toBe(1);
}

it('returns a refused cancellation refund by hand once when two officers approve at once (review 6P-12 n-3)', function () {
    [$refund, $action] = manual_return_waiting($this->payment->id, (string) $this->payment->provider_payment_id, $this->appointment, $this->user);

    $results = wi_race([approve_return($refund, $action), approve_return($refund, $action)]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(array_values(array_filter(array_column($results, 'ok'))))->toBe([true])
        ->and(DB::table('audit_logs')->where('action', 'refunds.action_approved')->count())->toBe(1);
    returned_once();
});

it('returns it once when the provider names it sent while the approval runs (review 6P-12 n-3)', function () {
    $pid = (string) $this->payment->provider_payment_id;
    [$refund, $action] = manual_return_waiting($this->payment->id, $pid, $this->appointment, $this->user);
    fake_gateway()->settleRefund($pid, $refund, 'SUCCEEDED');
    $check = function () use ($refund) {
        app(SystemRefunds::class)->send($refund);

        return true;
    };

    $results = wi_race([approve_return($refund, $action), $check]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok']);
    returned_once();
});

it('never pays the doctor the share of a refund being returned by hand, whichever of approval and payout wins (review 6P-12 n-3)', function () {
    [$refund, $action] = manual_return_waiting($this->payment->id, (string) $this->payment->provider_payment_id, $this->appointment, $this->user);
    config(['payouts.account_change_hold_hours' => 0, 'payouts.hold_days_after_completion' => 0]); // so the cancelled booking is old enough to be paid
    $doctor = DoctorProfile::query()->findOrFail(DB::table('appointments')->where('id', $this->appointment)->value('doctor_profile_id'));
    [$maker, $checker] = [account(Role::FinanceOfficer), account(Role::FinanceOfficer)];
    $account = app(PayoutAccounts::class)->set($doctor->id, ['method' => 'BANK', 'bank_code' => 'BDO', 'account_name' => 'Ana Santos', 'account_number' => PAYOUT_ACCOUNT_NUMBER], $maker, 'Verified against the letter');
    app(PayoutAccounts::class)->verify($doctor->id, $account->id, $checker, 'Checked the holder name and last four digits');
    $share = account_balance('DOCTOR_PAYABLE', $doctor->id); // of the cancelled booking, still on the books
    earn($doctor, 100000);
    expect($share)->toBeGreaterThan(0)->and(app(PayoutOperations::class)->withdrawable($doctor->id))->toBe(100000);
    $payout = function (int $amount) use ($doctor, $maker) {
        return function () use ($doctor, $maker, $amount) {
            try {
                app(PayoutOperations::class)->create($doctor->id, $amount, $maker);

                return true;
            } catch (PayoutRefused) {
                return false;
            }
        };
    };

    // One payout asks for the doctor's other money, one for that plus the share being returned.
    $results = wi_race([approve_return($refund, $action), $payout(100000 + $share), $payout(100000)]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok', 'ok'])
        ->and(array_column($results, 'ok'))->toBe([true, false, true])
        ->and((int) DB::table('doctor_payouts')->sum('net_amount'))->toBe(100000)
        ->and(account_balance('DOCTOR_PAYABLE', $doctor->id))->toBe(0);
    returned_once();
});
