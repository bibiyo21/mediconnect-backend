<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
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

/* Booking fees increment 5 on parallel database sessions: the record is written once, and terms that change during a booking. */

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'appointments.lock_timeout_ms' => 1500]);
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);

    $this->location = directory_clinic();
    $this->doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $this->location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $this->location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $this->doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $this->doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $this->location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($this->doctor->id);

    $this->slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->first();
    $this->user = patient_account();
    $patient = (string) PatientProfile::query()->where('user_id', $this->user->id)->value('id');
    $this->hold = app(SlotHolds::class)->hold($this->slot->id, $patient, $this->user)['id'];
    $this->hash = fn (): string => app(HoldTerms::class)->for($this->hold, $this->user, 'SELF_PAY')['terms']->hash;
});

afterEach(fn () => fresh_test_database());

it('writes one record when the same accepted booking arrives twice', function () {
    $hash = ($this->hash)();
    $book = fn () => app(AppointmentBooking::class)->book($this->hold, User::findOrFail($this->user->id), acceptedTerms: $hash)->id;

    $results = wi_race([$book, $book]);

    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([SlotUnavailable::class, 'ok'])
        ->and(DB::table('appointments')->count())->toBe(1)
        ->and(DB::table('appointment_terms')->count())->toBe(1);
});

it('books the accepted terms while a change is not yet saved, and refuses them once it is', function () {
    $hash = ($this->hash)();
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->location->id,
        'effective_from' => now()->subMinute(), 'cancellation_rule' => 'DEADLINE', 'booking_cancellation_hours' => 96]);

    expect(($this->hash)())->toBe($hash);
    $second->commit();
    expect(($this->hash)())->not->toBe($hash)
        ->and(fn () => app(AppointmentBooking::class)->book($this->hold, $this->user, acceptedTerms: $hash))->toThrow(InvalidAppointmentTransition::class)
        ->and(DB::table('appointments')->count())->toBe(0)
        ->and(DB::table('appointment_terms')->count())->toBe(0);

    $id = app(AppointmentBooking::class)->book($this->hold, $this->user, acceptedTerms: ($this->hash)())->id;
    expect(DB::table('appointment_terms')->where('appointment_id', $id)->value('free_cancellation_hours'))->toBe(96)
        ->and(json_decode((string) DB::table('appointments')->value('policy_snapshot'), true)['free_cancellation_hours'])->toBe(96);
});

it('books one of two patients who accept the same time\'s terms', function () {
    $hash = ($this->hash)();
    $other = patient_account();
    $patient = (string) PatientProfile::query()->where('user_id', $other->id)->value('id');

    $results = wi_race([
        fn () => app(AppointmentBooking::class)->book($this->hold, User::findOrFail($this->user->id), acceptedTerms: $hash)->id,
        fn () => app(SlotHolds::class)->hold($this->slot->id, $patient, User::findOrFail($other->id))['id'],
    ]);

    expect($results[0])->toHaveKey('ok')->and($results[1]['error'] ?? 'ok')->toBe(SlotUnavailable::class)
        ->and(DB::table('appointments')->count())->toBe(1)->and(DB::table('appointment_terms')->count())->toBe(1);
});
