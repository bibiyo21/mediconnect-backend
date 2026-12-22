<?php

use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** The shared world of the clinic payment tests: a rejected HMO visit on 2027-03-08 with clinic staff and a manager. */
function cp_world(object $t): void
{
    $t->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
    $t->seed(SchedulingPolicySeeder::class);
    [$t->clinicId, $t->locationId, $t->manager] = clinic_with_manager();
    $t->putJson("/api/v1/clinics/{$t->clinicId}/locations/{$t->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $t->manager)->assertOk();
    app('auth')->forgetGuards();
    [$t->doctor, $doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($t->clinicId, $t->locationId, $t->manager, $doctorHeaders);
    $service = $t->postJson('/api/v1/doctors/me/services', in_person($t->locationId, 65000), $doctorHeaders)->assertCreated()->json('data.id');
    $mode = $t->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $doctorHeaders)->assertOk()->json('data.service_mode_id');
    $t->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]]], $doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();

    $t->patient = patient_account();
    $patientHeaders = session_for($t->patient);
    $profile = (string) PatientProfile::where('user_id', $t->patient->id)->value('id');
    $hmo = hmo_org();
    $reviewer = account(Role::Admin)->id;
    hmo_accept($t->doctor->id, $hmo, $t->locationId, $reviewer);
    hmo_accredit($t->locationId, $hmo, $reviewer);
    $slot = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->value('id');
    $t->visit = hmo_book($patientHeaders, $slot, hmo_membership($profile, $hmo))->assertCreated()->json('data.id');
    $t->check = (string) DB::table('hmo_coverage_checks')->value('id');
    hmo_decide($t->manager, $t->check, 'REJECTED')->assertOk();

    $t->travelTo(CarbonImmutable::parse('2027-03-08 10:00', 'Asia/Manila'));
    [$t->staffUser, $t->staff] = clinic_member($t->clinicId, Role::ClinicStaff);
    [, $t->manager] = clinic_member($t->clinicId, Role::ClinicManager);
    $t->doctorHeaders = $doctorHeaders;
}

/** The doctor's session was made before the visit day: go back to it, run, and return to the visit day. */
function cp_as_doctor(Closure $work): void
{
    $now = CarbonImmutable::now();
    test()->travelTo(CarbonImmutable::parse('2027-03-03 10:01', 'Asia/Manila'));
    $work(test()->doctorHeaders);
    test()->travelTo($now);
}

function cp_consent(): void
{
    hmo_call('POST', 'hmos/coverage-checks/'.test()->check.'/self-pay-consent', session_for(test()->patient), ['consent' => true, 'accepted_fee_amount' => 65000])->assertOk();
}

function cp_complete(): void
{
    hmo_call('POST', 'appointments/'.test()->visit.'/check-in', test()->staff)->assertOk();
    hmo_call('POST', 'appointments/'.test()->visit.'/complete', test()->staff)->assertOk();
}

function cp_ready(): void
{
    cp_consent();
    cp_complete();
}

/** @param array<string, mixed> $body */
function cp_record(array $headers, array $body = ['amount_collected' => 65000], ?string $key = null): TestResponse
{
    return hmo_call('POST', 'appointments/'.test()->visit.'/clinic-payment', $headers, $body, $key);
}

function cp_void(array $headers, string $id, string $reason = 'WRONG_AMOUNT'): TestResponse
{
    return hmo_call('POST', "admin/clinic-payments/{$id}/void", $headers, ['reason' => $reason]);
}

/** A rule for this clinic, in force from the given moment. */
function cp_rate(int $basisPoints, string $from = '2000-01-01 00:00:00+00'): void
{
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC', 'scope_id' => test()->clinicId, 'rate_basis_points' => $basisPoints,
        'currency' => 'PHP', 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => $from]);
}

function cp_balance(string $account): int
{
    return (int) DB::table('financial_ledger')->where('account_type', $account)->sum(DB::raw("CASE direction WHEN 'D' THEN amount ELSE -amount END"));
}

/** A Finance session with a fresh step-up for an account that already exists. @return array<string, string> */
function cp_finance(User $user): array
{
    app(RoleAssignment::class)->assignApproved($user, Role::FinanceOfficer);
    app('auth')->forgetGuards();
    [$secret, , $access] = enroll_mfa($user->refresh());
    test()->travel(31)->seconds();
    test()->postJson('/api/v1/auth/mfa/step-up', ['code' => current_totp($secret)], bearer($access))->assertOk();
    app('auth')->forgetGuards();

    return bearer($access);
}

/** An account that is an authorized guardian of the visit's patient. */
function cp_guardian(): User
{
    $guardian = patient_account();
    $consent = DB::table('consent_records')->insertGetId(['user_id' => $guardian->id, 'consent_type' => 'GUARDIAN_AUTHORIZATION', 'document_version' => '1', 'granted' => true]);
    DB::table('dependents')->insert(['id' => (string) Str::uuid7(), 'guardian_patient_profile_id' => PatientProfile::where('user_id', $guardian->id)->value('id'),
        'dependent_patient_profile_id' => PatientProfile::where('user_id', test()->patient->id)->value('id'), 'relationship' => 'SIBLING',
        'authorization_status' => 'AUTHORIZED', 'authorized_at' => now(), 'consent_record_id' => $consent, 'created_at' => now(), 'updated_at' => now()]);

    return $guardian;
}

function cp_refused(Closure $write): bool
{
    try {
        DB::transaction($write);
    } catch (QueryException) {
        return true;
    }

    return false;
}
