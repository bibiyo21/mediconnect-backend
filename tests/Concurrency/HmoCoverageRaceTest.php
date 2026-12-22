<?php

use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Hmo\Services\CoverageDecisions;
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

/* 7B-1: the clinic's answer, a consent and hold expiry arriving together on real parallel sessions: one wins, never half of each. */

beforeEach(function () {
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
});

afterEach(fn () => fresh_test_database());

it('records one consent when the patient sends it twice at once', function () {
    [$patient, $check] = rejected_hmo_booking();
    $job = fn () => app(CoverageDecisions::class)->consentToSelfPay($patient, $check, 65000);

    $outcomes = wi_outcomes(wi_race([$job, $job]));
    sort($outcomes);

    expect($outcomes)->toContain('ok')->and(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->count())->toBe(1)
        ->and(Appointment::query()->sole()->status)->toBe('PENDING_PAYMENT');
});

it('either takes the consent or expires the booking, never both', function () {
    [$patient, $check] = rejected_hmo_booking();
    $hold = DB::table('appointment_slot_reservations')->value('id');
    // Ends while the two race.
    DB::table('appointment_slot_reservations')->where('id', $hold)->update(['expires_at' => now()->addMilliseconds(150)]);

    wi_race([
        fn () => app(CoverageDecisions::class)->consentToSelfPay($patient, $check, 65000),
        function () {
            usleep(150_000);

            return app(SlotHolds::class)->expireDue();
        },
    ]);

    $status = Appointment::query()->sole()->status;
    $consented = DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->exists();
    expect([$status, $consented])->toBeIn([['PENDING_PAYMENT', true], ['EXPIRED', false]]);
});

/**
 * A real HMO booking whose check the clinic rejected (the clinic's answer itself is covered in HmoBookingTest).
 *
 * @return array{0: User, 1: string} the patient and the check id
 */
function rejected_hmo_booking(): array
{
    test()->seed(SchedulingPolicySeeder::class);
    test()->seed(SpecialtySeeder::class);
    $location = directory_clinic();
    $doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    DB::table('doctor_services')->where('id', $service)->update(['fee_amount' => 65000]);
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($doctor->id);
    $slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->value('id');

    $patient = patient_account();
    $profile = (string) PatientProfile::query()->where('user_id', $patient->id)->value('id');
    $hmo = hmo_org();
    $card = hmo_membership($profile, $hmo);
    $by = account(Role::Admin)->id;
    DB::table('hmo_doctor_acceptance')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $doctor->id, 'hmo_id' => $hmo, 'clinic_location_id' => $location->id,
        'consultation_type' => 'IN_PERSON', 'effective_from' => '2020-01-01', 'verification_status' => 'VERIFIED', 'verified_by' => $by, 'verified_at' => now(), 'created_by' => $by]);
    DB::table('hmo_clinic_accreditations')->insert(['id' => (string) Str::uuid7(), 'clinic_location_id' => $location->id, 'hmo_id' => $hmo,
        'effective_from' => '2020-01-01', 'verification_status' => 'VERIFIED', 'created_by' => $by]);

    $hold = app(SlotHolds::class)->hold($slot, $profile, $patient)['id'];
    app(AppointmentBooking::class)->book($hold, $patient, $card);
    $check = (string) DB::table('hmo_coverage_checks')->value('id');
    DB::table('hmo_coverage_checks')->update(['status' => 'REJECTED', 'checked_by' => $by, 'checked_at' => now()]);

    return [$patient, $check];
}
