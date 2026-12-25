<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Modules\Payments\Services\PaymentSettlement;
use App\Modules\Rbac\Enums\Role;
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
use Illuminate\Support\Str;

/*
 * Booking fees increment 9, on committed data: the database refuses a booking that waits for the clinic without its online money, and the
 * races of a paid one end with one outcome, one refund at most and a ledger that balances.
 */

const PW_MIGRATION = 'database/migrations/2027_01_22_060000_guard_paid_bookings_waiting_for_the_clinic.php';

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'appointments.lock_timeout_ms' => 5000]);
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);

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
        'approval_mode' => 'MANUAL', 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($doctor->id);

    $this->slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->value('id');
    $this->user = patient_account();
    $patientId = (string) PatientProfile::query()->where('user_id', $this->user->id)->value('id');
    $this->hold = app(SlotHolds::class)->hold($this->slot, $patientId, $this->user)['id'];
    $hash = app(HoldTerms::class)->for($this->hold, $this->user, 'SELF_PAY')['terms']->hash;
    $this->id = app(AppointmentBooking::class)->book($this->hold, $this->user, null, $hash, PaymentChoice::ReservationFee)->id;
    $this->payment = app(PaymentCheckout::class)->start($this->id, PaymentMethod::Gcash, $this->user, null);
    fake_gateway()->settle((string) $this->payment->provider_payment_id, PaymentStatus::Paid);

    [$this->staffA, $this->staffB] = array_map(function () use ($location) {
        $user = account(Role::ClinicStaff);
        (new ClinicMember)->forceFill(['clinic_id' => $location->clinic_id, 'user_id' => $user->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()])->save();

        return $user->refresh();
    }, [1, 2]);
});

afterEach(fn () => fresh_test_database());

function pw_capture(): Closure
{
    $id = test()->payment->id;

    return function () use ($id) {
        app(PaymentSettlement::class)->sync($id, ConfirmedVia::Webhook);

        return true;
    };
}

function pw_act(string $action, User $user): Closure
{
    $appointment = test()->id;
    $userId = $user->id;

    return fn () => $action === 'cancel'
        ? app(AppointmentActions::class)->cancel($appointment, User::findOrFail($userId), CancellationReason::Other)->status
        : app(AppointmentActions::class)->{$action}($appointment, User::findOrFail($userId))->status;
}

function pw_status(): string
{
    return (string) DB::table('appointments')->where('id', test()->id)->value('status');
}

/** @return list<string> the reasons of the refunds */
function pw_refunds(): array
{
    return DB::table('refunds')->orderBy('id')->pluck('reason_code')->all();
}

/** True when the database refuses the write at commit, by the backstop. */
function pw_refused(Closure $write): bool
{
    try {
        DB::transaction($write);
    } catch (PDOException $e) { // a refused commit throws the plain one
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('online money of appointment');

        return true;
    }

    return false;
}

function pw_wait_by_hand(): void
{
    DB::table('appointments')->where('id', test()->id)->update(['status' => 'PENDING_CONFIRMATION', 'confirm_by' => now()->addDay()]);
}

/** The ledger of the one payment: captured once, every transaction with equal debits and credits. */
function pw_balanced(): void
{
    expect(DB::table('payment_transactions')->where('transaction_type', 'PAYMENT_CAPTURE')->count())->toBe(1);
    $uneven = DB::table('financial_ledger')->groupBy('payment_transaction_id')
        ->havingRaw("sum(CASE WHEN direction = 'D' THEN amount ELSE -amount END) <> 0")->pluck('payment_transaction_id')->all();
    expect($uneven)->toBe([]);
}

it('refuses by direct SQL a booking that waits for the clinic without the online money', function () {
    expect(pw_refused(fn () => pw_wait_by_hand()))->toBeTrue()->and(pw_status())->toBe('PENDING_PAYMENT');

    pw_capture()();

    expect(pw_status())->toBe('PENDING_CONFIRMATION')->and(pw_refunds())->toBe([]);
    pw_balanced();
});

it('keeps one refund for a booking that was not approved, by the database too', function (string $other) {
    pw_capture()();
    app(AppointmentActions::class)->decline($this->id, $this->staffA);
    $row = (array) DB::table('refunds')->sole();
    expect($row['reason_code'])->toBe('BOOKING_NOT_APPROVED')->and($row['status'])->toBe('APPROVED');

    expect(fn () => DB::transaction(fn () => DB::table('refunds')->insert([...$row, 'id' => (string) Str::uuid7(), 'reason_code' => $other, 'status' => $other === 'PATIENT_CANCELLATION' ? 'REQUESTED' : 'APPROVED'])))
        ->toThrow(QueryException::class, 'uq_refunds_');
})->with(['BOOKING_NOT_APPROVED', 'PATIENT_CANCELLATION', 'LATE_PAYMENT_SLOT_LOST']);

it('takes no person as requester or approver of that refund', function (string $column) {
    pw_capture()();
    app(AppointmentActions::class)->decline($this->id, $this->staffA);

    expect(fn () => DB::transaction(fn () => DB::table('refunds')->update([$column => $this->user->id])))->toThrow(QueryException::class, 'refunds_values_check');
})->with(['requested_by', 'approved_by']);

it('captures once when the same webhook is processed twice at once', function () {
    expect(wi_outcomes(wi_race([pw_capture(), pw_capture()])))->toBe(['ok', 'ok']);

    expect(pw_status())->toBe('PENDING_CONFIRMATION')->and(pw_refunds())->toBe([])
        ->and(DB::table('appointment_status_history')->where('to_status', 'PENDING_CONFIRMATION')->count())->toBe(1);
    pw_balanced();
});

it('waits for the clinic whichever of payment and hold expiry runs first', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);

    $results = wi_race([pw_capture(), fn () => app(SlotHolds::class)->expireDue()]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])->and(pw_status())->toBe('PENDING_CONFIRMATION')->and(pw_refunds())->toBe([]);
    pw_balanced();
});

it('gives the time to exactly one of a late payment and another patient', function () {
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);
    app(SlotHolds::class)->expireDue();
    $other = patient_account();
    $patient = (string) PatientProfile::query()->where('user_id', $other->id)->value('id');
    $slot = $this->slot;

    $results = wi_race([pw_capture(), fn () => app(SlotHolds::class)->hold($slot, $patient, User::findOrFail($other->id))['id']]);

    expect($results[0])->toHaveKey('ok');
    $waiting = pw_status() === 'PENDING_CONFIRMATION';
    $held = DB::table('appointment_slot_reservations')->where('patient_profile_id', $patient)->where('status', 'ACTIVE')->exists();
    expect($waiting xor $held)->toBeTrue()->and(pw_refunds())->toBe($waiting ? [] : ['LATE_PAYMENT_SLOT_LOST']);
    pw_balanced();
});

it('returns the money exactly once when the patient\'s cancel races the capture', function () {
    $results = wi_race([pw_capture(), pw_act('cancel', $this->user)]);

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])->and(pw_status())->toBe('CANCELLED');
    $waited = DB::table('appointment_status_history')->where('to_status', 'PENDING_CONFIRMATION')->exists();
    expect(pw_refunds())->toBe([$waited ? 'BOOKING_NOT_APPROVED' : 'CAPTURE_ON_CANCELLED_BOOKING'])
        ->and((int) DB::table('refunds')->value('amount'))->toBe(20000);
    pw_balanced();
});

it('gives one outcome and one refund at most when the clinic\'s answer races another', function (string $first, string $second) {
    pw_capture()();
    $who = fn (string $action, User $staff) => pw_act($action, $action === 'cancel' ? $this->user : $staff);

    $results = wi_race([$who($first, $this->staffA), $who($second, $this->staffB)]);

    $status = pw_status();
    expect(DB::table('appointment_status_history')->where('from_status', 'PENDING_CONFIRMATION')->count())->toBe(1);
    if ($status === 'CONFIRMED') {
        expect(pw_refunds())->toBe([]);
    } elseif (DB::table('appointment_status_history')->where('to_status', 'CONFIRMED')->exists()) {
        // Approved first, then cancelled by the patient: the normal rules, which Finance decides.
        expect(pw_refunds())->toBe(['PATIENT_CANCELLATION']);
    } else {
        expect($status)->toBe('CANCELLED')->and(pw_refunds())->toBe(['BOOKING_NOT_APPROVED']);
    }
    expect(collect(wi_outcomes($results))->filter(fn (string $o) => $o !== 'ok' && $o !== InvalidAppointmentTransition::class)->all())->toBe([]);
    pw_balanced();
})->with([['approve', 'approve'], ['approve', 'decline'], ['decline', 'decline'], ['approve', 'cancel'], ['decline', 'cancel']]);

it('gives one outcome when an answer races the expiry at the deadline', function (string $answer) {
    pw_capture()();
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $this->id)->value('confirm_by'))->addSecond());

    $results = wi_race([pw_act($answer, $answer === 'cancel' ? $this->user : $this->staffA), fn () => app(AppointmentActions::class)->expireUnanswered()]);

    expect(pw_refunds())->toBe(['BOOKING_NOT_APPROVED'])->and(pw_status())->toBeIn(['EXPIRED', 'CANCELLED'])
        ->and(DB::table('appointment_status_history')->where('from_status', 'PENDING_CONFIRMATION')->count())->toBe(1)
        ->and($results[1])->toHaveKey('ok');
    pw_balanced();
})->with(['approve', 'decline', 'cancel']);

it('ends nothing and refunds nothing when the refund cannot be written', function () {
    pw_capture()();
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'insert into "audit_logs"') && in_array('refunds.created', $query->bindings, true)) {
            throw new LogicException('died');
        }
    });

    expect(fn () => app(AppointmentActions::class)->decline($this->id, $this->staffA))->toThrow(LogicException::class)
        ->and(pw_status())->toBe('PENDING_CONFIRMATION')->and(pw_refunds())->toBe([]);
});

it('goes down and up, and will not go down over a paid booking that waits or was refunded', function () {
    $run = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => PW_MIGRATION, '--force' => true]);
    $rows = fn () => [DB::table('appointments')->get()->all(), DB::table('appointment_terms')->get()->all(), DB::table('refunds')->get()->all()];
    $before = $rows();

    $run('migrate:rollback');
    expect($rows())->toEqual($before)->and(pw_refused(fn () => pw_wait_by_hand()))->toBeFalse();
    DB::table('appointments')->where('id', $this->id)->update(['status' => 'PENDING_PAYMENT', 'confirm_by' => null]);
    $before = $rows();
    $run('migrate');
    expect($rows())->toEqual($before)->and(pw_refused(fn () => pw_wait_by_hand()))->toBeTrue();

    pw_capture()();
    expect(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);
    app(AppointmentActions::class)->decline($this->id, $this->staffA);
    expect(fn () => $run('migrate:rollback'))->toThrow(RuntimeException::class);
});
