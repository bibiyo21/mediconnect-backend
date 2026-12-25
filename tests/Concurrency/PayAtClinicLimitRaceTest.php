<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\HoldTerms;
use App\Modules\Patients\Models\PatientProfile;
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
use Illuminate\Validation\ValidationException;

/*
 * Booking fees increment 7 on parallel database sessions: the limits on unpaid bookings hold when two bookings are made at once, for one
 * patient and for two patients of one account. The patient and account locks order the count and the insert.
 */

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
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($doctor->id);
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->pluck('id')->all();

    $this->patient = patient_account();
    $this->patientId = (string) PatientProfile::query()->where('user_id', $this->patient->id)->value('id');
});

afterEach(fn () => fresh_test_database());

/** A job that books the held time to be paid at the clinic, on its own session. */
function unpaid_booking(string $slotId, string $patientId): Closure
{
    $patient = test()->patient;
    $hold = app(SlotHolds::class)->hold($slotId, $patientId, $patient)['id'];
    $hash = app(HoldTerms::class)->for($hold, $patient, 'SELF_PAY')['terms']->hash;

    return fn () => app(AppointmentBooking::class)->book($hold, User::findOrFail($patient->id), acceptedTerms: $hash, choice: PaymentChoice::Clinic)->status;
}

/** @param list<array<string, mixed>> $results */
function unpaid_expect_one(array $results): void
{
    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([ValidationException::class, 'ok'])
        ->and(DB::table('appointments')->count())->toBe(1)->and(DB::table('appointment_terms')->where('payment_choice', 'CLINIC')->count())->toBe(1);
}

it('lets one of two bookings made at once take the last place of a patient', function () {
    config(['appointments.unpaid_limits.upcoming_per_patient' => 1]);

    unpaid_expect_one(wi_race([unpaid_booking($this->slots[0], $this->patientId), unpaid_booking($this->slots[1], $this->patientId)]));
});

it('lets one of two bookings made at once take the last place of an account, each for another patient', function () {
    config(['appointments.unpaid_limits.upcoming_per_account' => 1]);
    app('auth')->forgetGuards();
    $child = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')],
        [...session_for($this->patient), 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');

    unpaid_expect_one(wi_race([unpaid_booking($this->slots[0], $this->patientId), unpaid_booking($this->slots[1], $child)]));
});
