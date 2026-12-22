<?php

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * HMO fixtures for 7A-3 (synthetic organizations and numbers only). Rows go in with the same normalization the service uses, so a test
 * matches the way production data would.
 */

/** An ACTIVE, VERIFIED organization (override columns in $extra). Returns its id. */
function hmo_org(string $name = 'Bituin Health Plans', array $extra = [], ?string $legal = null): string
{
    $n = app(HmoNameNormalizer::class)->normalize($name);
    $by = (string) ($extra['created_by'] ?? account(Role::Admin)->id);
    $id = (string) Str::uuid7();
    $verified = ($extra['verification_status'] ?? 'VERIFIED') === 'VERIFIED';
    DB::table('hmos')->insert([
        'id' => $id, 'canonical_name' => $name, 'legal_name' => $legal ?? $name, 'slug' => Str::slug($name).'-'.substr($id, -8),
        'normalized_name' => $n->normalizedName, 'match_key' => $n->matchKey, 'source_reference' => 'Synthetic test register',
        'verification_status' => 'VERIFIED', 'verified_at' => now(), 'verified_by' => $by, 'created_by' => $by,
        ...$extra, ...($verified ? [] : ['verified_at' => null, 'verified_by' => null]),
    ]);

    return $id;
}

function hmo_alias(string $hmoId, string $name, string $status = 'VERIFIED'): string
{
    $id = (string) Str::uuid7();
    DB::table('hmo_aliases')->insert([
        'id' => $id, 'hmo_id' => $hmoId, 'alias_name' => $name, 'normalized_alias' => app(HmoNameNormalizer::class)->normalize($name)->normalizedName,
        'alias_type' => 'BRAND', 'verification_status' => $status,
    ]);

    return $id;
}

/** A membership saved by a patient, under an organization or a pending submission. The number is synthetic. */
function hmo_membership(string $patientProfileId, ?string $hmoId, ?string $submissionId = null, string $hash = 'a'): string
{
    $id = (string) Str::uuid7();
    DB::table('hmo_memberships')->insert([
        'id' => $id, 'patient_profile_id' => $patientProfileId, 'hmo_id' => $hmoId, 'hmo_submission_id' => $submissionId,
        'membership_number_encrypted' => 'cipher', 'membership_number_hash' => str_repeat($hash, 64), 'member_name_encrypted' => 'cipher',
    ]);

    return $id;
}

function hmo_patient(): array
{
    $user = patient_account();

    return [$user, signed_in($user), (string) PatientProfile::where('user_id', $user->id)->value('id')];
}

/** A call to the HMO API with a fresh Idempotency-Key unless one is given. */
function hmo_call(string $method, string $path, array $headers, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$path, $body, [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function hmo_accept(string $doctorId, string $hmoId, ?string $locationId, string $by, array $extra = []): string
{
    $id = (string) Str::uuid7();
    $status = $extra['verification_status'] ?? 'VERIFIED';
    DB::table('hmo_doctor_acceptance')->insert(['id' => $id, 'doctor_profile_id' => $doctorId, 'hmo_id' => $hmoId, 'clinic_location_id' => $locationId,
        'consultation_type' => $locationId === null ? 'ONLINE' : 'IN_PERSON', 'effective_from' => '2027-01-01', 'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ...$extra, 'verification_status' => $status, 'verified_by' => $status === 'VERIFIED' ? $by : null, 'verified_at' => $status === 'VERIFIED' ? now() : null]);

    return $id;
}

function hmo_accredit(string $locationId, string $hmoId, string $by): void
{
    DB::table('hmo_clinic_accreditations')->insert(['id' => (string) Str::uuid7(), 'clinic_location_id' => $locationId, 'hmo_id' => $hmoId,
        'effective_from' => '2027-01-01', 'verification_status' => 'VERIFIED', 'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
}

function hmo_hold(array $headers, string $slotId): string
{
    return hmo_call('POST', 'availability/holds', $headers, ['slot_id' => $slotId])->assertCreated()->json('data.reservation_id');
}

function hmo_book(array $headers, string $slotId, string $card): TestResponse
{
    return hmo_call('POST', 'appointments', $headers, ['reservation_id' => hmo_hold($headers, $slotId), 'payer_type' => 'HMO', 'hmo_membership_id' => $card]);
}

function hmo_decide(array $headers, string $checkId, string $status): TestResponse
{
    return hmo_answer($headers, $checkId, ['status' => $status]);
}

/** An answer for the visit time the check's appointment has now (none for a walk-in). */
function hmo_answer(array $headers, string $checkId, array $body): TestResponse
{
    $at = DB::table('hmo_coverage_checks as c')->join('appointments as a', 'a.id', '=', 'c.appointment_id')->where('c.id', $checkId)->value('a.starts_at');

    return hmo_call('PATCH', "hmos/coverage-checks/{$checkId}", $headers, [...($at === null ? [] : ['expected_starts_at' => CarbonImmutable::parse((string) $at)->toIso8601ZuluString()]), ...$body]);
}

/**
 * A doctor who accepts an accredited HMO, a patient with a card, and next Monday's open times.
 *
 * @return array{0: User, 1: string, 2: string, 3: list<string>, 4: string} patient, profile, card, slot ids, an administrator
 */
function hmo_race_world(): array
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
    $slots = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->pluck('id')->all();

    $patient = patient_account();
    $profile = (string) PatientProfile::query()->where('user_id', $patient->id)->value('id');
    $hmo = hmo_org();
    $card = hmo_membership($profile, $hmo);
    $by = account(Role::Admin)->id;
    DB::table('hmo_doctor_acceptance')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $doctor->id, 'hmo_id' => $hmo, 'clinic_location_id' => $location->id,
        'consultation_type' => 'IN_PERSON', 'effective_from' => '2020-01-01', 'verification_status' => 'VERIFIED', 'verified_by' => $by, 'verified_at' => now(), 'created_by' => $by]);
    DB::table('hmo_clinic_accreditations')->insert(['id' => (string) Str::uuid7(), 'clinic_location_id' => $location->id, 'hmo_id' => $hmo,
        'effective_from' => '2020-01-01', 'verification_status' => 'VERIFIED', 'created_by' => $by]);

    return [$patient, $profile, $card, $slots, $by];
}
