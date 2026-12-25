<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Booking fees increment 6 on parallel database sessions: approve against decline, against the deadline, against the patient's cancel, and
 * two clinic people at once. One booking ends in one state, with one history row for the move.
 */

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'appointments.lock_timeout_ms' => 5000]);
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);

    $this->location = directory_clinic();
    $this->doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $this->location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    DB::table('doctor_services')->where('id', $service)->update(['fee_amount' => 0]);
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $this->location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $this->doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $this->doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $this->location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->location->id, 'effective_from' => '2026-01-01 00:00:00+00', 'approval_mode' => 'MANUAL']);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($this->doctor->id);
    $this->slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->first();

    $this->patient = patient_account();
    $patientId = (string) PatientProfile::query()->where('user_id', $this->patient->id)->value('id');
    $hold = app(SlotHolds::class)->hold($this->slot->id, $patientId, $this->patient)['id'];
    $hash = app(HoldTerms::class)->for($hold, $this->patient, 'SELF_PAY')['terms']->hash;
    $this->id = app(AppointmentBooking::class)->book($hold, $this->patient, acceptedTerms: $hash)->id;

    [$this->staffA, $this->staffB] = array_map(function () {
        $user = account(Role::ClinicStaff);
        (new ClinicMember)->forceFill(['clinic_id' => $this->location->clinic_id, 'user_id' => $user->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()])->save();

        return $user;
    }, [1, 2]);
});

afterEach(fn () => fresh_test_database());

/** The booking's one move out of waiting, its one notice to the patient, and a slot that matches. */
function approval_expect_one_end(string $id, string $status): void
{
    $slot = DB::table('appointments')->where('id', $id)->value('doctor_availability_slot_id');
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe($status)
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('from_status', 'PENDING_CONFIRMATION')->pluck('to_status')->all())->toBe([$status])
        ->and(DB::table('doctor_availability_slots')->where('id', $slot)->value('status'))->toBe($status === 'CONFIRMED' ? 'BOOKED' : 'OPEN')
        ->and(DB::table('notifications')->where('notifiable_id', test()->patient->id)->whereIn('type', ['appointments.confirmed', 'appointments.declined', 'appointments.expired', 'appointments.cancelled'])->count())->toBe(1);
}

it('approves once when two clinic people approve together', function () {
    $approve = fn (User $user) => fn () => app(AppointmentActions::class)->approve($this->id, User::findOrFail($user->id))->status;

    $results = wi_race([$approve($this->staffA), $approve($this->staffB)]);

    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([InvalidAppointmentTransition::class, 'ok']);
    approval_expect_one_end($this->id, 'CONFIRMED');
    expect(DB::table('audit_logs')->where('action', 'appointments.approved')->count())->toBe(1);
});

it('gives one outcome when an approval races a decline', function () {
    $results = wi_race([
        fn () => app(AppointmentActions::class)->approve($this->id, User::findOrFail($this->staffA->id))->status,
        fn () => app(AppointmentActions::class)->decline($this->id, User::findOrFail($this->staffB->id))->status,
    ]);

    $approved = isset($results[0]['ok']);
    expect(isset($results[1]['ok']))->toBe(! $approved)->and($results[$approved ? 1 : 0]['error'])->toBe(InvalidAppointmentTransition::class);
    approval_expect_one_end($this->id, $approved ? 'CONFIRMED' : 'CANCELLED');
});

it('gives one outcome when an approval just before the deadline races the expiry just after it', function () {
    $deadline = CarbonImmutable::parse((string) DB::table('appointments')->where('id', $this->id)->value('confirm_by'));

    // Each side has its own clock, so both are allowed to win: only the row lock decides.
    $results = wi_race([
        function () use ($deadline) {
            CarbonImmutable::setTestNow($deadline->subSecond());

            return app(AppointmentActions::class)->approve($this->id, User::findOrFail($this->staffA->id))->status;
        },
        function () use ($deadline) {
            CarbonImmutable::setTestNow($deadline->addSecond());

            return app(AppointmentActions::class)->expireUnanswered();
        },
    ]);

    $approved = isset($results[0]['ok']);
    expect($results[1]['ok'] ?? null)->toBe($approved ? 0 : 1);
    if (! $approved) {
        expect($results[0]['error'])->toBe(InvalidAppointmentTransition::class);
    }
    approval_expect_one_end($this->id, $approved ? 'CONFIRMED' : 'EXPIRED');
});

it('waits for an answer in progress and then leaves the answered booking alone', function () {
    $deadline = CarbonImmutable::parse((string) DB::table('appointments')->where('id', $this->id)->value('confirm_by'));
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    // Session 2 is the approval that got the row first.
    $second->table('appointments')->where('id', $this->id)->update(['status' => 'CONFIRMED']);

    $results = wi_race_with_parent([function () use ($deadline) {
        CarbonImmutable::setTestNow($deadline->addSecond());

        return app(AppointmentActions::class)->expireUnanswered();
    }], function () use ($second) {
        usleep(500_000);
        $second->commit();
    });

    expect($results[0]['ok'] ?? $results[0]['error'])->toBe(0)
        ->and(DB::table('appointments')->where('id', $this->id)->value('status'))->toBe('CONFIRMED');
});

it('ends cancelled, never approved after it, when an approval races the patient\'s cancel', function () {
    $results = wi_race([
        fn () => app(AppointmentActions::class)->approve($this->id, User::findOrFail($this->staffA->id))->status,
        fn () => app(AppointmentActions::class)->cancel($this->id, User::findOrFail($this->patient->id), CancellationReason::NoLongerNeeded)->status,
    ]);

    // The cancel always stands: a booking approved a moment earlier can still be cancelled.
    expect($results[1]['ok'] ?? $results[1]['error'])->toBe('CANCELLED');
    $approved = isset($results[0]['ok']);
    if (! $approved) {
        expect($results[0]['error'])->toBe(InvalidAppointmentTransition::class);
    }
    expect(DB::table('appointments')->where('id', $this->id)->value('status'))->toBe('CANCELLED')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $this->id)->orderBy('id')->pluck('to_status')->all())
        ->toBe($approved ? ['PENDING_CONFIRMATION', 'CONFIRMED', 'CANCELLED'] : ['PENDING_CONFIRMATION', 'CANCELLED'])
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slot->id)->value('status'))->toBe('OPEN');
});
