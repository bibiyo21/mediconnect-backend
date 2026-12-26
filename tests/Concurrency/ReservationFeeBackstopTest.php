<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\FeeWaiverReason;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Enums\RefundEligibility;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotAllowed;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Exceptions\SlotBusy;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Booking fees increment 8, on committed data: the database refuses to confirm a booking whose terms ask for money online before that
 * money is captured (also by direct SQL), and the payment races of PaymentRaceTest hold for a reservation fee of 200.00 of a 650.00 fee.
 */

const RF_MIGRATION = 'database/migrations/2027_01_19_060000_require_the_online_money_before_confirming.php';
const RF_WAIVER_MIGRATION = 'database/migrations/2027_01_20_060000_let_a_staff_waiver_confirm.php';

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
    DB::table('doctor_services')->where('id', $service)->update(['fee_amount' => 65000]);
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $location->id, 'effective_from' => '2026-01-01 00:00:00+00',
        'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($doctor->id);

    $this->slots = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->pluck('id')->all();
    $this->user = patient_account();
    [$this->appointment, $this->hold] = rfr_book($this->slots[0], $this->user, PaymentChoice::ReservationFee);
    $this->payment = app(PaymentCheckout::class)->start($this->appointment, PaymentMethod::Gcash, $this->user, null);
    expect($this->payment->amount)->toBe(20000);
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Paid);
});

afterEach(fn () => fresh_test_database());

/** @return array{0: string, 1: string} appointment id, hold id */
function rfr_book(string $slotId, User $user, ?PaymentChoice $choice): array
{
    $patient = (string) PatientProfile::query()->where('user_id', $user->id)->value('id');
    $hold = app(SlotHolds::class)->hold($slotId, $patient, $user)['id'];
    $hash = $choice === null ? null : app(HoldTerms::class)->for($hold, $user, 'SELF_PAY')['terms']->hash;
    // A booking without terms can only be made while the switch is off: at this clinic it is otherwise refused (update_required).
    $on = app(Settings::class)->get('booking.clinic_settings_enabled');
    app(Settings::class)->set('booking.clinic_settings_enabled', $choice === null ? false : $on);
    $id = app(AppointmentBooking::class)->book($hold, $user, null, $hash, $choice ?? PaymentChoice::FullOnline)->id;
    app(Settings::class)->set('booking.clinic_settings_enabled', $on);

    return [$id, $hold];
}

function rfr_sync(string $paymentId): Closure
{
    return function () use ($paymentId) {
        app(PaymentSettlement::class)->sync($paymentId, ConfirmedVia::Webhook);

        return true;
    };
}

/** True when the database refuses the write at commit, by the backstop. */
function rfr_refused(Closure $write): bool
{
    try {
        DB::transaction($write);
    } catch (PDOException $e) { // a refused commit throws the plain one
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('online money of appointment');

        return true;
    }

    return false;
}

function rfr_status(string $appointmentId, string $status): void
{
    DB::table('appointments')->where('id', $appointmentId)->update(['status' => $status]);
}

function rfr_captured_once(): void
{
    expect(DB::table('payment_transactions')->where('transaction_type', 'PAYMENT_CAPTURE')->pluck('amount')->all())->toBe([20000])
        ->and(DB::table('financial_ledger')->where('account_type', 'DOCTOR_PAYABLE')->where('direction', 'C')->sum('amount'))->toEqual(20000)
        ->and(DB::table('payments')->value('status'))->toBe('PAID')
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
}

it('refuses to confirm a booking before its online money is captured, by direct SQL', function (string $status) {
    expect(rfr_refused(fn () => rfr_status($this->appointment, $status)))->toBeTrue()
        ->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT');
})->with(['CONFIRMED', 'CHECKED_IN', 'IN_PROGRESS', 'COMPLETED', 'INTERRUPTED', 'NO_SHOW']);

it('refuses it too for a payment marked paid with no capture, and for a capture of less', function () {
    $paid = fn () => DB::table('payments')->where('id', $this->payment->id)->update(['status' => 'PAID', 'paid_at' => now()]);

    expect(rfr_refused(function () use ($paid) {
        $paid();
        rfr_status($this->appointment, 'CONFIRMED');
    }))->toBeTrue()
        ->and(rfr_refused(function () use ($paid) {
            $paid();
            DB::table('payment_transactions')->insert(['id' => $tx = (string) Str::uuid7(), 'transaction_type' => 'PAYMENT_CAPTURE', 'payment_id' => $this->payment->id, 'amount' => 19999, 'currency' => 'PHP', 'occurred_at' => now()]);
            foreach (['D' => 'GATEWAY_CLEARING', 'C' => 'DOCTOR_PAYABLE'] as $direction => $account) {
                DB::table('financial_ledger')->insert(['payment_transaction_id' => $tx, 'account_type' => $account, 'direction' => $direction, 'amount' => 19999, 'currency' => 'PHP', 'entry_at' => now()]);
            }
            rfr_status($this->appointment, 'CONFIRMED');
        }))->toBeTrue();
});

it('lets the capture confirm, and the visit go on afterwards', function () {
    rfr_sync($this->payment->id)();

    rfr_captured_once();
    expect(rfr_refused(fn () => rfr_status($this->appointment, 'CHECKED_IN')))->toBeFalse()
        ->and(rfr_refused(fn () => rfr_status($this->appointment, 'COMPLETED')))->toBeFalse();
});

it('does not count money booked for return, as for a booking cancelled before it arrived', function () {
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    rfr_sync($this->payment->id)();

    expect(DB::table('financial_ledger')->where('direction', 'C')->value('account_type'))->toBe('REFUND_PAYABLE')
        ->and(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeTrue();
});

it('refuses terms that ask money online for a booking already confirmed without it, and a reservation fee that is not the online part', function () {
    [$other] = rfr_book($this->slots[1], patient_account(), null); // no terms accepted
    rfr_status($other, 'CONFIRMED');
    $terms = (array) DB::table('appointment_terms')->where('appointment_id', $this->appointment)->sole();
    $insert = fn (array $changes) => fn () => DB::table('appointment_terms')->insert([...$terms, 'appointment_id' => $other, ...$changes]);

    expect(rfr_refused($insert([])))->toBeTrue();
    foreach ([['online_due' => 65000], ['online_due' => 0], ['deductible' => false, 'total_due' => 85000]] as $changes) {
        expect(fn () => DB::transaction($insert($changes)))->toThrow(QueryException::class, 'appointment_terms_reservation_fee_check');
    }
});

it('leaves bookings that ask nothing online as they were: no terms, pay at the clinic', function () {
    [$noTerms] = rfr_book($this->slots[1], patient_account(), null);
    DB::table('scheduling_policies')->where('scope_type', 'CLINIC_LOCATION')->update(['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => null, 'reservation_fee_deductible' => null]);
    [$atClinic] = rfr_book($this->slots[2], patient_account(), PaymentChoice::Clinic);

    expect(rfr_refused(fn () => rfr_status($noTerms, 'CONFIRMED')))->toBeFalse()
        ->and(rfr_refused(fn () => rfr_status($atClinic, 'CHECKED_IN')))->toBeFalse();
});

it('goes down and up, keeping the rows and refusing again', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_MIGRATION, '--force' => true]);
    // The later migration replaces the function; it goes down first and comes back last.
    $later = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_WAIVER_MIGRATION, '--force' => true]);
    $rows = fn () => [DB::table('appointments')->get()->all(), DB::table('appointment_terms')->get()->all()];
    $before = $rows();

    $later('migrate:rollback');
    $run('migrate:rollback');
    expect(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeFalse()
        ->and(Schema::hasTable('appointment_terms'))->toBeTrue();
    rfr_status($this->appointment, 'PENDING_PAYMENT');
    $run('migrate');
    $later('migrate');

    expect(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeTrue()
        ->and($rows()[1])->toEqual($before[1]);
});

/* The payment races, for a reservation fee. */

it('captures once when the same webhook is processed twice at once', function () {
    expect(wi_outcomes(wi_race([rfr_sync($this->payment->id), rfr_sync($this->payment->id)])))->toBe(['ok', 'ok']);

    rfr_captured_once();
});

it('confirms the paid booking whichever of payment and hold expiry runs first', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);

    $results = wi_race([rfr_sync($this->payment->id), fn () => app(SlotHolds::class)->expireDue()]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok']);
    rfr_captured_once();
    expect(DB::table('refunds')->count())->toBe(0);
});

it('gives the time to exactly one of a late payment and another patient', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);
    app(SlotHolds::class)->expireDue();
    $other = patient_account();
    $patient = (string) PatientProfile::query()->where('user_id', $other->id)->value('id');
    $slot = $this->slots[0];

    $results = wi_race([rfr_sync($this->payment->id), fn () => app(SlotHolds::class)->hold($slot, $patient, User::findOrFail($other->id))['id']]);

    expect($results[0])->toHaveKey('ok');
    $confirmed = DB::table('appointments')->value('status') === 'CONFIRMED';
    $held = DB::table('appointment_slot_reservations')->where('patient_profile_id', $patient)->where('status', 'ACTIVE')->exists();
    expect($confirmed xor $held)->toBeTrue()
        ->and(DB::table('refunds')->pluck('amount')->all())->toBe($confirmed ? [] : [20000]);
    if ($confirmed) {
        expect($results[1]['error'] ?? 'ok')->toBeIn([SlotUnavailable::class, SlotBusy::class]);
    }
});

it('refunds the whole fee exactly once when a cancel races the capture', function () {
    $appointment = $this->appointment;
    $userId = $this->user->id;

    $results = wi_race([rfr_sync($this->payment->id), fn () => app(AppointmentActions::class)->cancel($appointment, User::findOrFail($userId), CancellationReason::Other)->status]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])
        ->and(DB::table('appointments')->value('status'))->toBe('CANCELLED');
    $confirmedFirst = DB::table('appointment_status_history')->where('to_status', 'CONFIRMED')->exists();
    expect(DB::table('refunds')->get(['reason_code', 'amount'])->map(fn (object $r) => (array) $r)->all())
        ->toBe([['reason_code' => $confirmedFirst ? 'PATIENT_CANCELLATION' : 'CAPTURE_ON_CANCELLED_BOOKING', 'amount' => 20000]]);
});

/* Booking fees increment 12: a staff waiver is the one thing that may stand in for the captured money. */

function rfr_waiver(string $appointmentId, array $values = []): void
{
    DB::table('reservation_fee_waivers')->insert(['appointment_id' => $appointmentId, 'source' => 'STAFF', 'reason_code' => 'GOODWILL', 'amount_waived' => 20000,
        'authorized_by' => test()->user->id, ...$values]);
}

/** A manager of the clinic the booking is at. */
function rfr_manager(): User
{
    $manager = account();
    app(AssignsRoles::class)->assign($manager, Role::ClinicManager);
    $clinic = DB::table('clinic_locations')->where('id', DB::table('appointments')->where('id', test()->appointment)->value('clinic_location_id'))->value('clinic_id');
    (new ClinicMember)->forceFill(['clinic_id' => $clinic, 'user_id' => $manager->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => now()])->save();

    return $manager->refresh();
}

function rfr_waive(User $manager): Closure
{
    $appointment = test()->appointment;
    $id = $manager->id;

    return fn () => app(AppointmentActions::class)->waiveFee($appointment, User::findOrFail($id), FeeWaiverReason::Goodwill)->status;
}

it('lets a staff waiver of the whole reservation fee stand in for the money, and nothing else', function (array $waiver, bool $allowed) {
    rfr_waiver($this->appointment, $waiver);

    expect(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBe(! $allowed);
})->with([
    'a staff waiver of the fee' => [[], true],
    'a follow-up rule waiver' => [['source' => 'POLICY', 'reason_code' => 'FOLLOW_UP', 'authorized_by' => null], false],
    'a part of the fee' => [['amount_waived' => 19999], false],
    'more than the fee' => [['amount_waived' => 20001], false],
]);

it('lets no staff waiver open a booking to be paid in full online, nor another booking', function () {
    [$full] = rfr_book($this->slots[1], patient_account(), PaymentChoice::FullOnline);
    rfr_waiver($full);
    expect(rfr_refused(fn () => rfr_status($full, 'CONFIRMED')))->toBeTrue()
        ->and(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeTrue();
});

it('takes no staff waiver with a reason outside the list', function () {
    expect(fn () => DB::transaction(fn () => rfr_waiver($this->appointment, ['reason_code' => 'DIABETES'])))
        ->toThrow(QueryException::class, 'reservation_fee_waivers_values_reason_check');
});

it('waives once when two managers do it at the same moment', function () {
    $results = wi_race([rfr_waive(rfr_manager()), rfr_waive(rfr_manager())]);

    expect(wi_outcomes($results))->toContain('ok', InvalidAppointmentTransition::class)
        ->and(DB::table('reservation_fee_waivers')->count())->toBe(1)
        ->and(DB::table('appointment_status_history')->where('to_status', 'CONFIRMED')->count())->toBe(1);
});

it('ends with the fee either paid or waived when the two race, never both kept', function () {
    $results = wi_race([rfr_sync($this->payment->id), rfr_waive(rfr_manager())]);

    expect($results[0])->toHaveKey('ok')->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED')->and(DB::table('payments')->value('status'))->toBe('PAID');
    if (DB::table('reservation_fee_waivers')->exists()) {
        expect($results[1])->toHaveKey('ok')
            ->and(DB::table('refunds')->get(['reason_code', 'amount', 'status'])->map(fn (object $r) => (array) $r)->all())->toBe([['reason_code' => 'SERVICE_ISSUE', 'amount' => 20000, 'status' => 'REQUESTED']])
            ->and(DB::table('financial_ledger')->where('direction', 'C')->pluck('account_type')->all())->toBe(['REFUND_PAYABLE']);
    } else {
        expect($results[1]['error'])->toBe(InvalidAppointmentTransition::class)->and(DB::table('refunds')->count())->toBe(0);
        rfr_captured_once();
    }
});

it('gives no waiver to a hold that has ended, whichever of waiver and expiry runs first', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);

    $results = wi_race([rfr_waive(rfr_manager()), fn () => app(SlotHolds::class)->expireDue()]);

    expect($results[0]['error'])->toBe(InvalidAppointmentTransition::class)->and($results[1])->toHaveKey('ok')
        ->and(DB::table('appointments')->value('status'))->toBe('EXPIRED')->and(DB::table('reservation_fee_waivers')->count())->toBe(0);
});

it('keeps one outcome when a cancel races the waiver', function () {
    $appointment = $this->appointment;
    $userId = $this->user->id;

    $results = wi_race([rfr_waive(rfr_manager()), fn () => app(AppointmentActions::class)->cancel($appointment, User::findOrFail($userId), CancellationReason::Other)->status]);

    expect($results[1])->toHaveKey('ok')->and(DB::table('appointments')->value('status'))->toBe('CANCELLED')
        ->and(DB::table('reservation_fee_waivers')->count())->toBe(isset($results[0]['ok']) ? 1 : 0)->and(DB::table('refunds')->count())->toBe(0);
    // The money that was on its way still goes back in full.
    rfr_sync($this->payment->id)();
    expect(DB::table('refunds')->get(['reason_code', 'amount'])->map(fn (object $r) => (array) $r)->all())->toBe([['reason_code' => 'CAPTURE_ON_CANCELLED_BOOKING', 'amount' => 20000]]);
});

it('leaves nothing payable when a payment start races the waiver', function () {
    DB::table('payments')->where('id', $this->payment->id)->update(['status' => 'FAILED']);
    $appointment = $this->appointment;
    $userId = $this->user->id;

    $results = wi_race([rfr_waive(rfr_manager()), fn () => app(PaymentCheckout::class)->start($appointment, PaymentMethod::Gcash, User::findOrFail($userId), null)->id]);

    expect($results[0])->toHaveKey('ok')->and($results[1]['error'] ?? PaymentNotAllowed::class)->toBe(PaymentNotAllowed::class)
        ->and(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
    // A payment that got in first is closed by the job the waiver queued.
    foreach (DB::table('payments')->whereIn('status', PaymentStatus::open())->pluck('id') as $open) {
        rfr_sync($open)();
    }
    expect(DB::table('payments')->whereIn('status', PaymentStatus::open())->count())->toBe(0)->and(DB::table('payment_transactions')->count())->toBe(0);
});

it('leaves nothing half done when the worker dies during a waiver, and the retry finishes', function () {
    $waive = rfr_waive(rfr_manager());
    $crash = true;
    DB::listen(function ($query) use (&$crash) {
        if ($crash && str_contains($query->sql, 'insert into "audit_logs"') && in_array('appointments.fee_waived', $query->bindings, true)) {
            throw new LogicException('died');
        }
    });

    expect($waive)->toThrow(LogicException::class)
        ->and(DB::table('reservation_fee_waivers')->count())->toBe(0)->and(DB::table('appointments')->value('status'))->toBe('PENDING_PAYMENT');
    $crash = false;
    expect($waive())->toBe('CONFIRMED')->and(DB::table('reservation_fee_waivers')->count())->toBe(1);
});

it('goes down and up for the waiver rule, and will not go down over a waived booking', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_WAIVER_MIGRATION, '--force' => true]);
    $rows = fn () => [DB::table('appointments')->get()->all(), DB::table('appointment_terms')->get()->all()];
    $before = $rows();

    $run('migrate:rollback');
    rfr_waiver($this->appointment);
    expect(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeTrue();
    $run('migrate');
    expect($rows())->toEqual($before)->and(rfr_refused(fn () => rfr_status($this->appointment, 'CONFIRMED')))->toBeFalse()
        ->and(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);
});

/* Review book8 A-3: what direct SQL as the app's own database user could still do. No application path does any of it. */

it('lets nobody move a payment to another booking or change what it was for', function (array $change) {
    [$other] = rfr_book($this->slots[1], patient_account(), null);
    rfr_sync($this->payment->id)();
    $change = isset($change['payable_id']) ? ['payable_id' => $other] : $change;

    expect(fn () => DB::transaction(fn () => DB::table('payments')->where('id', $this->payment->id)->update($change)))
        ->toThrow(QueryException::class, 'cannot be changed');
})->with([[['payable_id' => null]], [['amount' => 65000]], [['currency' => 'USD']]]);

it('keeps the booking of any payment, with or without accepted terms', function () {
    [$other] = rfr_book($this->slots[1], patient_account(), null);
    [$third] = rfr_book($this->slots[2], patient_account(), null);
    $user = User::findOrFail((string) DB::table('appointments')->where('id', $other)->value('booked_by_user_id'));
    $payment = app(PaymentCheckout::class)->start($other, PaymentMethod::Gcash, $user, null);

    expect(fn () => DB::transaction(fn () => DB::table('payments')->where('id', $payment->id)->update(['payable_id' => $third])))
        ->toThrow(QueryException::class, 'cannot be changed');
});

it('takes no terms that say full online with nothing online, or at the clinic with something', function (array $changes) {
    [$other] = rfr_book($this->slots[1], patient_account(), null);
    $terms = (array) DB::table('appointment_terms')->where('appointment_id', $this->appointment)->sole();

    expect(fn () => DB::transaction(fn () => DB::table('appointment_terms')->insert([...$terms, 'appointment_id' => $other, ...$changes])))
        ->toThrow(QueryException::class, 'appointment_terms_whole_choice_check');
})->with([
    'full online, nothing online' => [['payment_choice' => 'FULL_ONLINE', 'online_due' => 0]],
    'full online, a part online' => [['payment_choice' => 'FULL_ONLINE', 'online_due' => 20000]],
    'at the clinic, something online' => [['payment_choice' => 'CLINIC', 'online_due' => 20000]],
]);

it('keeps a cancelled booking cancelled, paid or not', function (string $status) {
    rfr_sync($this->payment->id)();
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);

    expect(fn () => DB::transaction(fn () => rfr_status($this->appointment, $status)))->toThrow(PDOException::class, 'stays cancelled')
        ->and(DB::table('appointments')->value('status'))->toBe('CANCELLED');
})->with(['CONFIRMED', 'PENDING_PAYMENT', 'COMPLETED']);

it('goes down and up for these guards, and refuses no row that is already there', function () {
    $migration = 'database/migrations/2027_01_21_060000_guard_payments_terms_and_cancelled_bookings.php';
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);
    [$other] = rfr_book($this->slots[1], patient_account(), null);
    $terms = (array) DB::table('appointment_terms')->where('appointment_id', $this->appointment)->sole();

    $run('migrate:rollback');
    DB::table('appointment_terms')->insert([...$terms, 'appointment_id' => $other, 'payment_choice' => 'FULL_ONLINE', 'online_due' => 0]);
    $run('migrate');

    expect(DB::table('appointment_terms')->where('appointment_id', $other)->value('online_due'))->toBe(0)
        ->and(fn () => DB::transaction(fn () => DB::table('payments')->where('id', $this->payment->id)->update(['amount' => 20001])))->toThrow(QueryException::class, 'cannot be changed');
});

it('freezes the amount and currency of a payment whose booking has no accepted terms (review book12 B-4)', function () {
    app(Settings::class)->set('booking.clinic_settings_enabled', false);
    [$other] = rfr_book($this->slots[1], patient_account(), null);
    $user = User::findOrFail((string) DB::table('appointments')->where('id', $other)->value('booked_by_user_id'));
    $payment = app(PaymentCheckout::class)->start($other, PaymentMethod::Gcash, $user, null);
    $migration = 'database/migrations/2027_01_23_060000_freeze_the_amount_of_every_payment.php';
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);
    $change = fn (array $to) => fn () => DB::transaction(fn () => DB::table('payments')->where('id', $payment->id)->update($to));

    expect(DB::table('appointment_terms')->where('appointment_id', $other)->exists())->toBeFalse()
        ->and($change(['amount' => 99900]))->toThrow(QueryException::class, 'cannot be changed')
        ->and($change(['currency' => 'USD']))->toThrow(QueryException::class, 'cannot be changed');

    // Down restores what it was; up freezes again and refuses no row that is already there.
    $run('migrate:rollback');
    $change(['amount' => 99900])();
    $run('migrate');
    expect((int) DB::table('payments')->where('id', $payment->id)->value('amount'))->toBe(99900)
        ->and($change(['amount' => 65000]))->toThrow(QueryException::class, 'cannot be changed');
});

it('counts no money that went back to an unanswered request, also by direct SQL (review book9 B-4)', function () {
    DB::table('scheduling_policies')->whereNotNull('scope_id')->update(['approval_mode' => 'MANUAL']);
    [$other] = rfr_book($this->slots[1], $user = patient_account(), PaymentChoice::ReservationFee);
    $payment = app(PaymentCheckout::class)->start($other, PaymentMethod::Gcash, $user, null);
    fake_gateway()->settle((string) $payment->provider_payment_id, PaymentStatus::Paid);
    rfr_sync($payment->id)();
    expect(DB::table('appointments')->where('id', $other)->value('status'))->toBe('PENDING_CONFIRMATION');
    DB::table('appointments')->where('id', $other)->update(['confirm_by' => CarbonImmutable::now()->subMinute()]);
    app(AppointmentActions::class)->expireUnanswered();
    expect(DB::table('appointments')->where('id', $other)->value('status'))->toBe('EXPIRED')
        ->and(DB::table('refunds')->where('payment_id', $payment->id)->value('reason_code'))->toBe('BOOKING_NOT_APPROVED');
    $migration = 'database/migrations/2027_01_24_060000_do_not_count_returned_money_for_confirming.php';
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);
    $refused = fn (string $status) => rfr_refused(fn () => rfr_status($other, $status));

    expect($refused('CONFIRMED'))->toBeTrue()->and($refused('PENDING_CONFIRMATION'))->toBeTrue();

    $run('migrate:rollback');
    expect($refused('CONFIRMED'))->toBeFalse();
    DB::table('appointments')->where('id', $other)->update(['status' => 'EXPIRED']);
    $run('migrate');
    expect($refused('CONFIRMED'))->toBeTrue();
});

it('never cancels on the automatic-return promise once an approval has won the race (web18b)', function () {
    DB::table('scheduling_policies')->whereNotNull('scope_id')->update(['approval_mode' => 'MANUAL']);
    [$other] = rfr_book($this->slots[1], $user = patient_account(), PaymentChoice::ReservationFee);
    $payment = app(PaymentCheckout::class)->start($other, PaymentMethod::Gcash, $user, null);
    fake_gateway()->settle((string) $payment->provider_payment_id, PaymentStatus::Paid);
    rfr_sync($payment->id)();
    $manager = rfr_manager();
    $userId = $user->id;

    $results = wi_race([
        fn () => app(AppointmentActions::class)->approve($other, User::findOrFail($manager->id))->status,
        fn () => app(AppointmentActions::class)->cancel($other, User::findOrFail($userId), CancellationReason::Other, RefundEligibility::Full->value, true)->status,
    ]);

    $status = DB::table('appointments')->where('id', $other)->value('status');
    $refunds = DB::table('refunds')->where('payment_id', $payment->id)->pluck('reason_code')->all();
    // Either the withdrawal came first and the money went back by itself, or the approval did and nothing was cancelled.
    expect([$status, $refunds])->toBeIn([['CANCELLED', ['BOOKING_NOT_APPROVED']], ['CONFIRMED', []]])
        ->and(isset($results[0]['ok']))->toBe($status === 'CONFIRMED')->and(isset($results[1]['ok']))->toBe($status === 'CANCELLED');
});

/* Booking fees increment 13: desk part-payments of a self-pay visit. */

/** The reservation fee captured and the visit completed, by the clinic's own manager; 450.00 is left to pay there. */
function rfr_completed_visit(): User
{
    rfr_sync(test()->payment->id)();
    $manager = rfr_manager();
    // The slot is days ahead and the database clock decides, so the visit's state is set directly.
    DB::table('appointments')->where('id', test()->appointment)->update(['status' => 'COMPLETED', 'starts_at' => now()->subHour(), 'ends_at' => now()->subMinutes(30)]);
    DB::table('appointment_status_history')->insert(['appointment_id' => test()->appointment, 'from_status' => 'CHECKED_IN', 'to_status' => 'COMPLETED',
        'actor_type' => 'STAFF', 'occurred_at' => now()]);

    return $manager;
}

function rfr_desk(User $manager, int $amount): Closure
{
    $appointment = test()->appointment;
    $id = $manager->id;

    return fn () => app(ClinicPaymentRecords::class)->record(User::findOrFail($id), $appointment, $amount, null, 'CASH')->id;
}

/** A row written past the application, as the app's own database user. */
function rfr_desk_row(User $manager, int $amount): Closure
{
    $row = (array) DB::table('clinic_payments')->first();

    return fn () => DB::table('clinic_payments')->insert([...$row, 'id' => (string) Str::uuid7(), 'amount_collected' => $amount, 'recorded_by' => $manager->id]);
}

it('never records more than is due at the clinic when two part-payments race', function (int $each, int $written) {
    $manager = rfr_completed_visit();

    $results = wi_race([rfr_desk($manager, $each), rfr_desk($manager, $each)]);

    expect(count(array_filter($results, fn (array $r) => isset($r['ok']))))->toBe($written)
        ->and((int) DB::table('clinic_payments')->sum('amount_collected'))->toBe($each * $written)
        ->and(DB::table('audit_logs')->where('action', 'clinic_payments.recorded')->count())->toBe($written);
})->with(['each the whole balance' => [45000, 1], 'each more than half' => [30000, 1], 'both within it' => [20000, 2]]);

it('records one of two part-payments that both name the rest their form showed, though both would fit', function () {
    $manager = rfr_completed_visit();
    $other = rfr_manager();
    $appointment = $this->appointment;
    $job = fn (string $id) => fn () => app(ClinicPaymentRecords::class)->record(User::findOrFail($id), $appointment, 10000, null, 'CASH', expectedBalance: 45000)->id;

    $results = wi_race([$job($manager->id), $job($other->id)]);

    expect(array_count_values(wi_outcomes($results))['ok'] ?? 0)->toBe(1)->and(DB::table('clinic_payments')->count())->toBe(1);
});

it('keeps the balance right when a void races a new part-payment', function () {
    $manager = rfr_completed_visit();
    $record = rfr_desk($manager, 45000)();
    $financeId = account(Role::FinanceOfficer)->id;

    wi_race([fn () => app(ClinicPaymentRecords::class)->void(User::findOrFail($financeId), $record, 'WRONG_AMOUNT')->id, rfr_desk($manager, 45000)]);

    expect((int) DB::table('clinic_payments')->whereNull('voided_at')->sum('amount_collected'))->toBeIn([0, 45000])
        ->and(DB::table('clinic_payments')->whereNotNull('voided_at')->count())->toBe(1);
});

it('refuses by direct SQL more than is due, also from two at once, and any change to a recorded row', function () {
    $manager = rfr_completed_visit();
    $record = rfr_desk($manager, 20000)();
    $add = rfr_desk_row($manager, 25001);

    expect(fn () => DB::transaction($add))->toThrow(PDOException::class, 'more than is due');
    $results = wi_race([fn () => DB::transaction(rfr_desk_row($manager, 25000)), fn () => DB::transaction(rfr_desk_row($manager, 25000))]);
    expect(count(array_filter($results, fn (array $r) => array_key_exists('ok', $r))))->toBe(1)
        ->and((int) DB::table('clinic_payments')->sum('amount_collected'))->toBe(45000)
        ->and(fn () => DB::transaction(fn () => DB::table('clinic_payments')->where('id', $record)->update(['amount_collected' => 1])))->toThrow(QueryException::class, 'can only be voided')
        ->and(fn () => DB::transaction(fn () => DB::table('clinic_payments')->where('id', $record)->update(['method' => 'CARD'])))->toThrow(QueryException::class, 'can only be voided')
        ->and(fn () => DB::transaction(fn () => DB::table('clinic_payments')->where('id', $record)->delete()))->toThrow(QueryException::class);
});

/** A row for the visit, built by hand: what a direct SQL write as the app's own database user could try. */
function rfr_desk_values(User $manager, array $values = []): array
{
    $visit = DB::table('appointments as a')->join('clinic_locations as l', 'l.id', '=', 'a.clinic_location_id')->where('a.id', test()->appointment)->first(['a.*', 'l.clinic_id']);

    return ['id' => (string) Str::uuid7(), 'appointment_id' => $visit->id, 'clinic_id' => $visit->clinic_id, 'clinic_location_id' => $visit->clinic_location_id,
        'doctor_profile_id' => $visit->doctor_profile_id, 'kind' => 'SELF_PAY', 'method' => 'CASH', 'amount_due' => 45000, 'amount_collected' => 100,
        'currency' => 'PHP', 'commission_amount' => 0, 'visit_completed_at' => now(), 'recorded_by' => $manager->id, 'recorded_at' => now(), ...$values];
}

it('refuses by direct SQL the desk rows the service never writes (review book13b B-4)', function (array $values, string $status, string $message) {
    $manager = rfr_completed_visit();
    DB::table('appointments')->where('id', $this->appointment)->update(['status' => $status]);

    expect(fn () => DB::transaction(fn () => DB::table('clinic_payments')->insert(rfr_desk_values($manager, $values))))->toThrow(PDOException::class, $message);
    expect(DB::table('clinic_payments')->count())->toBe(0);
})->with([
    'a visit that is not completed' => [[], 'CONFIRMED', 'not completed'],
    'commission on self-pay money' => [['commission_amount' => 10], 'COMPLETED', 'clinic_payments_values_check'],
    'another currency than the booking' => [['currency' => 'USD'], 'COMPLETED', 'currency'],
    'an HMO record on a self-pay visit' => [['kind' => 'HMO_FALLBACK', 'amount_due' => 65000, 'amount_collected' => 65000], 'COMPLETED', 'not an HMO visit'],
]);

it('goes down and up for the tighter desk rules, leaving what was recorded', function () {
    $migration = 'database/migrations/2027_01_26_060000_tighten_desk_payments.php';
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);
    $manager = rfr_completed_visit();
    rfr_desk($manager, 20000)();
    $add = fn () => DB::transaction(fn () => DB::table('clinic_payments')->insert(rfr_desk_values($manager, ['currency' => 'USD'])));

    $run('migrate:rollback');
    // The older rules still hold, and take the row the newer ones refuse.
    expect(fn () => DB::transaction(rfr_desk_row($manager, 25001)))->toThrow(PDOException::class, 'more than is due');
    $add();
    $run('migrate');

    expect(DB::table('clinic_payments')->count())->toBe(2)->and($add)->toThrow(PDOException::class, 'not in its currency');
});

it('looks for desk records only once it holds the table, so a rollback loses none (review book13b N-1)', function () {
    $manager = rfr_completed_visit();
    $migration = 'database/migrations/2027_01_25_060000_add_self_pay_desk_payments.php';
    Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => 'database/migrations/2027_01_26_060000_tighten_desk_payments.php', '--force' => true]);
    // The whole balance: the only desk record the rules of before this table change would still accept, as an HMO one.
    $row = rfr_desk_values($manager, ['amount_collected' => 45000]);

    $results = wi_race_with_parent([function () use ($migration) {
        usleep(400_000);
        Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);

        return 'rolled back';
    }], fn () => DB::transaction(function () use ($row) {
        DB::table('clinic_payments')->insert($row);
        usleep(1_400_000);
    }));

    expect($results[0])->not->toHaveKey('ok')
        ->and(Schema::hasColumn('clinic_payments', 'kind'))->toBeTrue()
        ->and(DB::table('clinic_payments')->value('method'))->toBe('CASH');
});

it('goes down and up for desk payments, and will not go down over a recorded one', function () {
    $migration = 'database/migrations/2027_01_25_060000_add_self_pay_desk_payments.php';
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $migration, '--force' => true]);
    // The newer table hangs on the same function, so it goes first, as a real rollback would have it.
    Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => RF_DISCOUNT_MIGRATION, '--force' => true]);

    $run('migrate:rollback');
    expect(Schema::hasColumn('clinic_payments', 'kind'))->toBeFalse();
    $run('migrate');
    $manager = rfr_completed_visit();
    DB::transaction(fn () => DB::table('clinic_payments')->insert(rfr_desk_values($manager, ['amount_collected' => 20000])));

    expect(Schema::hasColumn('clinic_payments', 'kind'))->toBeTrue()
        ->and(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);
});

/* Booking fees increment 10: a refund row is permanent (review book9 N-2), and the outcome of a missed visit holds under a race. */

const RF_TERMS_MIGRATION = 'database/migrations/2027_01_27_060000_add_refund_terms_to_appointment_terms.php';
const RF_REFUND_ROWS_MIGRATION = 'database/migrations/2027_01_28_060000_add_no_show_refunds_and_keep_refund_rows.php';

/** True when the commit is refused because a refund row is permanent. */
function rfr_kept(Closure $write): bool
{
    try {
        DB::transaction($write);
    } catch (PDOException $e) {
        expect($e->getCode())->toBe('23001')->and($e->getMessage())->toContain('refund');

        return true;
    }

    return false;
}

function rfr_refund(string $paymentId, array $values = []): string
{
    DB::table('refunds')->insert(['id' => $id = (string) Str::uuid7(), 'payment_id' => $paymentId, 'amount' => 20000, 'currency' => 'PHP',
        'reason_code' => 'PATIENT_CANCELLATION', 'status' => 'REQUESTED', ...$values]);

    return $id;
}

it('commits no deletion and no new amount, payment or reason of a refund', function (string $write) {
    rfr_sync($this->payment->id)();
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    $row = fn () => (array) DB::table('refunds')->sole();
    $before = $row();

    expect(rfr_kept(fn () => match ($write) {
        'delete' => DB::table('refunds')->delete(),
        'amount' => DB::table('refunds')->update(['amount' => 1]),
        'reason' => DB::table('refunds')->update(['reason_code' => 'ADMIN']),
    }))->toBeTrue()->and($row())->toBe($before)
        // What becomes of a refund is still written.
        ->and(rfr_kept(fn () => DB::table('refunds')->update(['decision_note' => 'Checked'])))->toBeFalse();
})->with(['delete', 'amount', 'reason']);

it('still fills in the amount of an entry made without a usable one', function () {
    rfr_sync($this->payment->id)();
    rfr_refund($this->payment->id, ['amount' => 0, 'reason_code' => 'SERVICE_ISSUE', 'reason_note' => 'AMOUNT_MISMATCH']);

    expect(rfr_kept(fn () => DB::table('refunds')->update(['amount' => 100])))->toBeFalse()
        ->and(rfr_kept(fn () => DB::table('refunds')->update(['amount' => 200])))->toBeTrue();
});

it('records one outcome when a no-show and the clinic cancel race', function () {
    rfr_sync($this->payment->id)();
    $manager = rfr_manager();
    $appointment = $this->appointment;
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $appointment)->value('starts_at'))->addHour());

    $results = wi_race([
        fn () => app(AppointmentActions::class)->noShow($appointment, User::findOrFail($manager->id))->status,
        fn () => app(AppointmentActions::class)->cancel($appointment, User::findOrFail($manager->id), CancellationReason::ClinicClosed)->status,
    ]);

    $status = DB::table('appointments')->where('id', $appointment)->value('status');
    expect(array_count_values(wi_outcomes($results))['ok'] ?? 0)->toBe(1)
        ->and(DB::table('refunds')->get(['reason_code', 'amount'])->map(fn (object $r) => (array) $r)->all())
        // Missed: the fee is kept and nothing else was paid. Cancelled by the clinic: everything goes back.
        ->toBe($status === 'NO_SHOW' ? [] : [['reason_code' => 'DOCTOR_CANCELLATION', 'amount' => 20000]]);
});

it('goes down and up for the refund rows, and will not go down over a missed-visit refund', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_REFUND_ROWS_MIGRATION, '--force' => true]);
    rfr_sync($this->payment->id)();
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    $rows = fn () => DB::table('refunds')->get()->all();
    $before = $rows();

    $run('migrate:rollback');
    expect(rfr_kept(fn () => DB::table('refunds')->update(['amount' => 1])))->toBeFalse();
    DB::table('refunds')->update(['amount' => 20000]);
    $run('migrate');
    expect($rows())->toEqual($before)->and(rfr_kept(fn () => DB::table('refunds')->delete()))->toBeTrue();

    rfr_refund($this->payment->id, ['reason_code' => 'PATIENT_NO_SHOW', 'payment_id' => rfr_other_payment()]);
    expect(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);
});

/** A second captured payment, of another booking. */
function rfr_other_payment(): string
{
    $user = patient_account();
    [$appointment] = rfr_book(test()->slots[1], $user, PaymentChoice::ReservationFee);
    $payment = app(PaymentCheckout::class)->start($appointment, PaymentMethod::Gcash, $user, null);
    fake_gateway()->settle((string) $payment->provider_payment_id, PaymentStatus::Paid);
    rfr_sync($payment->id)();

    return $payment->id;
}

it('goes down and up for the refund terms, and will not go down over accepted ones', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_TERMS_MIGRATION, '--force' => true]);
    expect(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);

    fresh_test_database();
    $run('migrate:rollback');
    expect(Schema::hasColumn('appointment_terms', 'noshow_refund_percent'))->toBeFalse();
    $run('migrate');
    expect(Schema::hasColumn('appointment_terms', 'noshow_refund_percent'))->toBeTrue();
});

const RF_REFUND_CAP_MIGRATION = 'database/migrations/2027_01_29_060000_cap_refunds_at_the_captured_money.php';

/** A row of a kind nothing else writes, so that no one-per-payment index answers for the cap. */
function rfr_admin(string $paymentId, array $values = []): Closure
{
    return fn () => rfr_refund($paymentId, ['reason_code' => 'ADMIN', ...$values]);
}

/** True when the database refuses the write as more than the payment captured. */
function rfr_above(Closure $write): bool
{
    try {
        DB::transaction($write);
    } catch (PDOException $e) {
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('captured');

        return true;
    }

    return false;
}

it('inserts no refund above the captured money (review book10 nit 3)', function () {
    $id = $this->payment->id;
    // Nothing captured yet.
    expect(rfr_above(rfr_admin($id, ['amount' => 1])))->toBeTrue();
    rfr_sync($id)();

    expect(rfr_above(rfr_admin($id, ['amount' => 20001])))->toBeTrue()
        ->and(rfr_above(rfr_admin($id, ['amount' => 20001, 'status' => 'REJECTED', 'rejected_by' => $this->user->id, 'rejected_at' => now()])))->toBeTrue()
        ->and(rfr_above(rfr_admin($id, ['amount' => 100, 'currency' => 'USD'])))->toBeTrue()
        // Nor two that together ask for more than it: one of 150.00 leaves 50.00.
        ->and(rfr_above(rfr_admin($id, ['amount' => 15000])))->toBeFalse()
        ->and(rfr_above(rfr_admin($id, ['amount' => 5001])))->toBeTrue()
        ->and(rfr_above(rfr_admin($id, ['amount' => 5000])))->toBeFalse()
        ->and((int) DB::table('refunds')->sum('amount'))->toBe(20000);
});

it('raises no entry without an amount above the captured money (review book10 nit 3)', function () {
    rfr_sync($this->payment->id)();
    rfr_refund($this->payment->id, ['amount' => 0, 'reason_code' => 'SERVICE_ISSUE', 'reason_note' => 'AMOUNT_MISMATCH']);

    expect(rfr_above(fn () => DB::table('refunds')->update(['amount' => 20001])))->toBeTrue()
        ->and(rfr_above(fn () => DB::table('refunds')->update(['amount' => 20000])))->toBeFalse();
});

it('takes one of two refunds of the whole payment inserted at once (review book10 nit 3)', function () {
    rfr_sync($this->payment->id)();
    $id = $this->payment->id;

    $results = wi_race([
        fn () => DB::transaction(rfr_admin($id)),
        fn () => DB::transaction(rfr_admin($id, ['reason_code' => 'PATIENT_CANCELLATION'])),
    ]);

    expect(array_count_values(wi_outcomes($results))['ok'] ?? 0)->toBe(1)->and(DB::table('refunds')->count())->toBe(1);
});

it('neither empties nor changes who asked for a refund once that is set (review book10 nit 3)', function () {
    rfr_sync($this->payment->id)();
    $other = patient_account()->id;
    rfr_refund($this->payment->id, ['requested_by' => null]);
    // Naming who asked, where nobody was named, is still written.
    expect(rfr_kept(fn () => DB::table('refunds')->update(['requested_by' => $this->user->id])))->toBeFalse()
        ->and(rfr_kept(fn () => DB::table('refunds')->update(['requested_by' => null])))->toBeTrue()
        ->and(rfr_kept(fn () => DB::table('refunds')->update(['requested_by' => $other])))->toBeTrue()
        ->and(DB::table('refunds')->value('requested_by'))->toBe($this->user->id);
});

it('goes down and up for the refund cap, and keeps the rows', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_REFUND_CAP_MIGRATION, '--force' => true]);
    rfr_sync($this->payment->id)();
    app(AppointmentActions::class)->cancel($this->appointment, $this->user, CancellationReason::Other);
    $rows = fn () => DB::table('refunds')->get()->all();
    $before = $rows();
    $asker = fn (?string $id) => fn () => DB::table('refunds')->update(['requested_by' => $id]);

    $run('migrate:rollback');
    // Down, only what this file added is gone: who asked can be rewritten again, and the rows stay permanent.
    expect(rfr_kept($asker(null)))->toBeFalse()
        ->and(rfr_kept($asker($this->user->id)))->toBeFalse()
        ->and(rfr_kept(fn () => DB::table('refunds')->delete()))->toBeTrue();
    $run('migrate');

    expect($rows())->toEqual($before)->and(rfr_kept($asker(null)))->toBeTrue()
        ->and(rfr_above(rfr_admin($this->payment->id, ['amount' => 1])))->toBeTrue();
});

const RF_DISCOUNT_MIGRATION = 'database/migrations/2027_01_30_060000_create_clinic_discounts.php';

/* Booking fees increment 14: the lawful discount counts against what is due at the clinic, in the database as in the application. */

function rfr_discount(User $manager, int $amount): Closure
{
    $appointment = test()->appointment;
    $id = $manager->id;

    return fn () => app(ClinicPaymentRecords::class)->discount(User::findOrFail($id), $appointment, 'PWD', $amount)->id;
}

/** @param array<string, mixed> $values */
function rfr_discount_row(User $manager, array $values): Closure
{
    $visit = DB::table('appointments')->where('id', test()->appointment)->first();
    $clinic = DB::table('clinic_locations')->where('id', $visit->clinic_location_id)->value('clinic_id');

    return fn () => DB::table('clinic_discounts')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $visit->id, 'clinic_id' => $clinic,
        'clinic_location_id' => $visit->clinic_location_id, 'kind' => 'SENIOR_CITIZEN', 'amount' => 100, 'currency' => 'PHP', 'recorded_by' => $manager->id,
        'recorded_at' => now(), ...$values]);
}

/** What the two tables say the visit no longer owes. */
function rfr_closed(): int
{
    return (int) DB::table('clinic_payments')->whereNull('voided_at')->sum('amount_collected') + (int) DB::table('clinic_discounts')->whereNull('voided_at')->sum('amount');
}

it('never takes more off and collects more than is due when a discount and a payment race', function (int $paid, int $discount, int $written) {
    $manager = rfr_completed_visit();

    $results = wi_race([rfr_desk($manager, $paid), rfr_discount(rfr_manager(), $discount)]);

    expect(count(array_filter($results, fn (array $r) => isset($r['ok']))))->toBe($written)
        ->and(DB::table('clinic_payments')->count() + DB::table('clinic_discounts')->count())->toBe($written)->and(rfr_closed())->toBeLessThanOrEqual(45000);
})->with(['together above the rest' => [40000, 9000, 1], 'both within it' => [36000, 9000, 2]]);

it('records one discount when two people record the visit\'s at once', function () {
    $manager = rfr_completed_visit();

    $results = wi_race([rfr_discount($manager, 100), rfr_discount(rfr_manager(), 100)]);

    expect(count(array_filter($results, fn (array $r) => isset($r['ok']))))->toBe(1)->and(DB::table('clinic_discounts')->count())->toBe(1);
});

it('refuses by direct SQL a discount or a payment past what is due, and any change to a discount but one void', function () {
    $manager = rfr_completed_visit();
    rfr_desk($manager, 40000)();
    $other = rfr_manager();

    expect(fn () => DB::transaction(rfr_discount_row($manager, ['amount' => 5001])))->toThrow(PDOException::class, 'more than is due')
        ->and(fn () => DB::transaction(rfr_discount_row($manager, ['amount' => 0])))->toThrow(PDOException::class, 'clinic_discounts_values_check')
        ->and(fn () => DB::transaction(rfr_discount_row($manager, ['kind' => 'HMO_FALLBACK'])))->toThrow(PDOException::class, 'clinic_discounts_values_check')
        ->and(fn () => DB::transaction(rfr_discount_row($manager, ['currency' => 'USD'])))->toThrow(PDOException::class, 'not in its currency');

    DB::transaction(rfr_discount_row($manager, ['amount' => 5000]));
    $row = DB::table('clinic_discounts');
    expect(fn () => DB::transaction(rfr_desk_row($manager, 1)))->toThrow(PDOException::class, 'more than is due')
        ->and(fn () => DB::transaction(rfr_discount_row($manager, ['amount' => 1])))->toThrow(PDOException::class)
        ->and(fn () => $row->clone()->update(['amount' => 1]))->toThrow(PDOException::class, 'only be voided')
        ->and(fn () => $row->clone()->update(['voided_at' => now(), 'voided_by' => $manager->id, 'void_reason' => 'OTHER']))->toThrow(PDOException::class, 'clinic_discounts_values_check')
        ->and(fn () => $row->clone()->delete())->toThrow(PDOException::class);

    $row->clone()->update(['voided_at' => now(), 'voided_by' => $other->id, 'void_reason' => 'OTHER']);
    expect(fn () => $row->clone()->update(['void_reason' => 'WRONG_VISIT']))->toThrow(PDOException::class, 'only be voided');
    DB::transaction(rfr_desk_row($manager, 5000));
    expect(rfr_closed())->toBe(45000);
});

it('goes down and up for the lawful discounts, and will not go down over a recorded one', function () {
    $manager = rfr_completed_visit();
    $migrate = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => RF_DISCOUNT_MIGRATION, '--force' => true]);
    DB::transaction(rfr_discount_row($manager, ['amount' => 100]));
    expect(fn () => $migrate('migrate:rollback'))->toThrow(RuntimeException::class, 'lawful discounts are recorded')->and(DB::table('clinic_discounts')->count())->toBe(1);

    DB::connection('pgsql_owner')->statement('TRUNCATE clinic_discounts');
    try {
        $migrate('migrate:rollback');
        expect(Schema::hasTable('clinic_discounts'))->toBeFalse();
        // The function of before counts the payments alone again.
        DB::transaction(fn () => DB::table('clinic_payments')->insert(rfr_desk_values($manager, ['amount_collected' => 45000])));
        expect(fn () => DB::transaction(rfr_desk_row($manager, 1)))->toThrow(PDOException::class, 'more than is due');
    } finally {
        $migrate('migrate');
    }
    expect(fn () => DB::transaction(rfr_discount_row($manager, ['amount' => 1])))->toThrow(PDOException::class, 'more than is due');
});
