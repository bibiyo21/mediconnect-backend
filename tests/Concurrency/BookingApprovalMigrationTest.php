<?php

use Database\Seeders\RbacSeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/* Booking fees increment 6: the deadline column goes and comes back, and a rollback does not strand a waiting booking. */

beforeEach(fn () => fresh_test_database());

afterEach(fn () => fresh_test_database());

const CONFIRM_BY_MIGRATION = 'database/migrations/2027_01_15_060000_add_confirm_by_to_appointments.php';

function approval_migrate(string $command): void
{
    Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => CONFIRM_BY_MIGRATION, '--force' => true]);
}

/** A waiting booking with the rows it needs, written directly. */
function approval_waiting_row(): string
{
    $location = directory_clinic();
    $doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $doctor->id, 'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $user = patient_account();
    DB::table('appointments')->insert(['id' => $id = (string) Str::uuid7(), 'reference_code' => 'MCWAIT2222',
        'patient_profile_id' => DB::table('patient_profiles')->where('user_id', $user->id)->value('id'), 'booked_by_user_id' => $user->id, 'doctor_profile_id' => $doctor->id,
        'clinic_location_id' => $location->id, 'doctor_service_id' => $service, 'doctor_service_mode_id' => $mode, 'consultation_type' => 'IN_PERSON',
        'starts_at' => '2027-03-08 09:00:00+08', 'ends_at' => '2027-03-08 09:20:00+08', 'timezone' => 'Asia/Manila', 'status' => 'PENDING_CONFIRMATION',
        'payer_type' => 'SELF_PAY', 'fee_amount' => 0, 'confirm_by' => '2027-03-07 09:00:00+08']);

    return $id;
}

it('migrates down and up, leaving appointments as they were', function () {
    approval_migrate('migrate:rollback');
    expect(Schema::hasColumn('appointments', 'confirm_by'))->toBeFalse();
    approval_migrate('migrate');

    expect(Schema::hasColumn('appointments', 'confirm_by'))->toBeTrue()
        ->and(DB::table('pg_indexes')->where('indexname', 'appointments_confirm_by_waiting')->exists())->toBeTrue();
});

it('refuses to roll back while a booking waits for the clinic', function () {
    $this->seed(RbacSeeder::class);
    $this->seed(SpecialtySeeder::class);
    $id = approval_waiting_row();

    expect(fn () => approval_migrate('migrate:rollback'))->toThrow(RuntimeException::class, 'waiting for the clinic')
        ->and(DB::table('appointments')->where('id', $id)->value('confirm_by'))->not->toBeNull();
});
