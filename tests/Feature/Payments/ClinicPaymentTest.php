<?php

use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Contracts\DoctorPayable;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Increment 7C-1 (HAG-93): the clinic records what an HMO patient paid at the desk, the clinic owes the platform commission on it, Finance
 * can void a wrong record. Synthetic data only.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $this->manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $this->manager, $doctorHeaders);
    $service = $this->postJson('/api/v1/doctors/me/services', in_person($this->locationId, 65000), $doctorHeaders)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $doctorHeaders)->assertOk()->json('data.service_mode_id');
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]]], $doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();

    $this->patient = patient_account();
    $patientHeaders = session_for($this->patient);
    $profile = (string) PatientProfile::where('user_id', $this->patient->id)->value('id');
    $hmo = hmo_org();
    $reviewer = account(Role::Admin)->id;
    hmo_accept($this->doctor->id, $hmo, $this->locationId, $reviewer);
    hmo_accredit($this->locationId, $hmo, $reviewer);
    $slot = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->value('id');
    $this->visit = hmo_book($patientHeaders, $slot, hmo_membership($profile, $hmo))->assertCreated()->json('data.id');
    $this->check = (string) DB::table('hmo_coverage_checks')->value('id');
    hmo_decide($this->manager, $this->check, 'REJECTED')->assertOk();

    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00', 'Asia/Manila'));
    [$this->staffUser, $this->staff] = clinic_member($this->clinicId, Role::ClinicStaff);
    [, $this->manager] = clinic_member($this->clinicId, Role::ClinicManager);
    $this->doctorHeaders = $doctorHeaders;
});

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

it('records the whole fee, charges the clinic its commission and leaves the doctor\'s money alone', function () {
    cp_rate(1000);
    cp_ready();

    $data = cp_record($this->staff)->assertCreated()->json('data');

    expect($data)->toMatchArray(['appointment_id' => $this->visit, 'amount_due' => 65000, 'amount_collected' => 65000, 'currency' => 'PHP', 'shortfall_reason' => null, 'voided_at' => null])
        ->not->toHaveKey('commission_amount');
    $row = DB::table('clinic_payments')->sole();
    expect([(int) $row->commission_amount, (int) $row->rate_basis_points, $row->scope_type, $row->clinic_id, $row->recorded_by])->toBe([6500, 1000, 'CLINIC', $this->clinicId, $this->staffUser->id])
        ->and(cp_balance('COMMISSION_RECEIVABLE'))->toBe(6500)->and(cp_balance('PLATFORM_COMMISSION'))->toBe(-6500)
        ->and(DB::table('financial_ledger')->count())->toBe(2)->and(DB::table('financial_ledger')->where('account_type', 'DOCTOR_PAYABLE')->count())->toBe(0)
        ->and(DB::table('financial_ledger')->where('account_type', 'COMMISSION_RECEIVABLE')->value('account_owner_id'))->toBe($this->clinicId)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('takes less than the fee only with the matching reason, never more', function () {
    cp_rate(1000);
    cp_ready();

    foreach ([
        [['amount_collected' => 65001], 'amount_collected'], [['amount_collected' => -1], 'amount_collected'], [[], 'amount_collected'],
        [['amount_collected' => 52000], 'shortfall_reason'], [['amount_collected' => 65000, 'shortfall_reason' => 'CLINIC_DISCOUNT'], 'shortfall_reason'],
        [['amount_collected' => 0, 'shortfall_reason' => 'PARTIAL_PAYMENT'], 'shortfall_reason'], [['amount_collected' => 1, 'shortfall_reason' => 'NOT_COLLECTED'], 'shortfall_reason'],
        [['amount_collected' => 52000, 'shortfall_reason' => 'PWD_DISCOUNT'], 'shortfall_reason'],
    ] as [$body, $field]) {
        cp_record($this->staff, $body)->assertStatus(422)->assertJsonValidationErrors($field);
    }
    expect(DB::table('clinic_payments')->count())->toBe(0);

    cp_record($this->staff, ['amount_collected' => 52000, 'shortfall_reason' => 'LEGAL_DISCOUNT'])->assertCreated();
    expect((int) DB::table('clinic_payments')->value('commission_amount'))->toBe(5200);
});

it('records nothing collected and a 0% rate as a row without any posting', function (int $rate, array $body) {
    cp_rate($rate);
    cp_ready();

    cp_record($this->staff, $body)->assertCreated();

    expect((int) DB::table('clinic_payments')->value('commission_amount'))->toBe(0)->and(DB::table('payment_transactions')->count())->toBe(0);
})->with([
    '0% rate' => [0, ['amount_collected' => 65000]],
    'nothing collected' => [1000, ['amount_collected' => 0, 'shortfall_reason' => 'NOT_COLLECTED']],
]);

it('uses the rule in force when the visit was completed, not when it was recorded', function () {
    cp_ready();
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:10', 'Asia/Manila'));
    cp_rate(2000, '2027-03-08 10:05:00+08');

    cp_record($this->staff)->assertCreated();

    expect((int) DB::table('clinic_payments')->value('commission_amount'))->toBe(0)->and(DB::table('clinic_payments')->value('scope_type'))->toBe('PLATFORM');
});

it('refuses until the visit is self-pay, agreed to, completed and unrecorded', function () {
    $refused = fn (string $reason) => cp_record($this->staff)->assertStatus(409)->assertJsonPath('reason_code', $reason);
    $actions = fn () => hmo_call('GET', "appointments/{$this->visit}", $this->staff)->assertOk()->json('data.allowed_actions');

    DB::table('hmo_coverage_checks')->update(['status' => 'VERIFIED']);
    $refused('not_self_pay_at_clinic');
    DB::table('hmo_coverage_checks')->update(['status' => 'REJECTED']);
    $refused('consent_missing');
    cp_consent();
    $refused('visit_not_completed');
    expect($actions())->not->toContain('record_clinic_payment');
    cp_complete();
    expect($actions())->toContain('record_clinic_payment');

    cp_record($this->staff)->assertCreated();
    $refused('already_recorded');
    expect($actions())->not->toContain('record_clinic_payment')->and(DB::table('clinic_payments')->count())->toBe(1);
});

it('refuses a visit without a fee', function () {
    cp_ready();
    DB::table('appointments')->update(['fee_amount' => 0]);
    cp_record($this->staff, ['amount_collected' => 0])->assertStatus(409)->assertJsonPath('reason_code', 'nothing_to_pay');
});

it('lets only clinic staff and managers of the visit\'s location record, with no global shortcut', function () {
    cp_ready();
    [, $otherClinic, $otherManager] = clinic_with_manager('Reyes Clinic');
    $secondBranch = add_location($this->clinicId, $this->manager);
    [, $elsewhere] = clinic_member($this->clinicId, Role::ClinicStaff, $secondBranch);
    [, $removed] = clinic_member($this->clinicId, Role::ClinicStaff, status: 'REMOVED');

    cp_record($otherManager)->assertNotFound();
    cp_record($elsewhere)->assertNotFound();
    cp_record($removed)->assertNotFound();
    cp_record(hmo_patient()[1])->assertNotFound();
    cp_record(session_for($this->patient))->assertForbidden();
    cp_record(session_for(account(Role::Admin)))->assertStatus(404);
    cp_record(session_for(account(Role::SuperAdmin)))->assertStatus(404);
    cp_record(session_for(account(Role::FinanceOfficer)))->assertStatus(404);
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$this->visit}/clinic-payment", ['amount_collected' => 1], ['Idempotency-Key' => (string) Str::uuid7()])->assertUnauthorized();
    cp_as_doctor(fn (array $doctor) => cp_record($doctor)->assertForbidden());
    expect(DB::table('clinic_payments')->count())->toBe(0);
});

it('does not let staff record their own payment', function () {
    cp_ready();
    app(AssignsRoles::class)->assign($this->patient, Role::ClinicStaff);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $this->patient->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()]);

    cp_record(session_for($this->patient->refresh()))->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
});

it('replays the same request and refuses the replay once the caller lost the role', function () {
    cp_ready();
    $key = (string) Str::uuid7();
    $first = cp_record($this->staff, key: $key)->assertCreated()->json('data.id');

    cp_record($this->staff, key: $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first);
    expect(DB::table('clinic_payments')->count())->toBe(1);

    DB::table('clinic_members')->where('user_id', $this->staffUser->id)->update(['status' => 'REMOVED', 'removed_at' => now()]);
    cp_record($this->staff, key: $key)->assertForbidden()->assertJsonPath('code', 'IDEMPOTENCY_AUTHORITY_CHANGED');
});

it('voids by Finance with a step-up: the commission is reversed and the visit can be recorded again', function () {
    cp_rate(1000);
    cp_ready();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');
    [, $finance] = admin_session(Role::FinanceOfficer);

    cp_void($finance, $id)->assertOk()->assertJsonPath('data.void_reason', 'WRONG_AMOUNT')->assertJsonPath('data.commission_amount', 6500);
    expect(cp_balance('COMMISSION_RECEIVABLE'))->toBe(0)->and(cp_balance('PLATFORM_COMMISSION'))->toBe(0)->and(cp_balance('DOCTOR_PAYABLE'))->toBe(0)
        ->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->value('reverses_transaction_id'))
        ->toBe(DB::table('payment_transactions')->where('transaction_type', 'COMMISSION')->value('id'));
    cp_void($finance, $id)->assertStatus(409)->assertJsonPath('reason_code', 'already_voided');
    hmo_call('GET', "appointments/{$this->visit}", $this->staff)->assertOk()->assertJsonPath('data.clinic_payment', null);

    cp_record($this->staff, ['amount_collected' => 30000, 'shortfall_reason' => 'PARTIAL_PAYMENT'])->assertCreated();
    expect(cp_balance('COMMISSION_RECEIVABLE'))->toBe(3000)->and(DB::table('clinic_payments')->count())->toBe(2);
});

it('lets only Finance or a super admin void, never someone who is part of it', function () {
    cp_ready();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');

    foreach ([$this->staff, $this->manager, session_for($this->patient), session_for(account(Role::Admin))] as $headers) {
        cp_void($headers, $id)->assertForbidden();
    }
    cp_as_doctor(fn (array $doctor) => cp_void($doctor, $id)->assertForbidden());
    [, $noStepUp] = admin_session(Role::FinanceOfficer, stepUp: false);
    cp_void($noStepUp, $id)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');

    [$finance, $headers] = admin_session(Role::FinanceOfficer);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $finance->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()]);
    cp_void($headers, $id)->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
    cp_void(admin_session(Role::FinanceOfficer)[1], (string) Str::uuid7())->assertNotFound();
    cp_void(admin_session(Role::FinanceOfficer)[1], $id, 'because')->assertStatus(422);
    expect(DB::table('clinic_payments')->value('voided_at'))->toBeNull();

    cp_void(admin_session(Role::SuperAdmin)[1], $id)->assertOk();
});

it('does not let Finance void a record they made, or one about their own visit or their own dependant', function (string $who) {
    cp_ready();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');
    $user = match ($who) {
        'recorder' => $this->staffUser,
        'doctor' => $this->doctor->user()->firstOrFail(),
        'patient' => $this->patient,
        'guardian' => cp_guardian(),
    };
    DB::table('clinic_members')->where('user_id', $this->staffUser->id)->update(['status' => 'REMOVED', 'removed_at' => now()]);

    cp_void(cp_finance($user), $id)->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');

    expect(DB::table('clinic_payments')->value('voided_at'))->toBeNull();
})->with(['recorder', 'doctor', 'patient', 'guardian']);

it('does not let a guardian who works at the clinic record the dependant\'s payment', function () {
    cp_ready();
    $guardian = cp_guardian();
    app(AssignsRoles::class)->assign($guardian, Role::ClinicStaff);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $guardian->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()]);

    cp_record(session_for($guardian->refresh()))->assertForbidden()->assertJsonPath('reason_code', 'conflict_of_interest');
});

it('records a visit whose coverage could not be checked', function () {
    cp_ready();
    DB::table('hmo_coverage_checks')->update(['status' => 'UNAVAILABLE']);

    cp_record($this->staff)->assertCreated();
});

it('leaves the doctor\'s withdrawable amount as it was through a record and a void, and audits the void without logging it', function () {
    cp_rate(1000);
    earn($this->doctor, 90000, commission: 9000);
    $money = fn () => [app(DoctorPayable::class)->withdrawable($this->doctor->id, 'PHP', CarbonImmutable::now()), cp_balance('DOCTOR_PAYABLE')];
    $before = $money();
    expect($before[0])->toBe(81000);
    cp_ready();
    Event::fake([MessageLogged::class]);

    $id = cp_record($this->staff)->assertCreated()->json('data.id');
    expect($money())->toBe($before);
    [, $finance] = admin_session(Role::FinanceOfficer);
    cp_void($finance, $id)->assertOk();

    expect($money())->toBe($before);
    $log = DB::table('audit_logs')->where('action', 'clinic_payments.voided')->sole();
    expect(array_keys(json_decode($log->changes, true)))->toEqualCanonicalizing(['appointment_id', 'amount_collected', 'commission_amount', 'void_reason'])
        ->and($log->clinic_id)->toBe($this->clinicId);
    Event::assertNotDispatched(MessageLogged::class);
});

it('refuses a clinic reversal that names no original posting', function () {
    cp_rate(1000);
    cp_ready();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');

    expect(cp_refused(fn () => DB::table('payment_transactions')->insert(['id' => (string) Str::uuid7(), 'transaction_type' => 'REVERSAL', 'clinic_payment_id' => $id,
        'amount' => 6500, 'currency' => 'PHP', 'occurred_at' => now()])))->toBeTrue();
});

it('shows each reader what they may see, and keeps patient and HMO data out of notices and audit', function () {
    cp_rate(1000);
    cp_ready();
    cp_record($this->manager, ['amount_collected' => 52000, 'shortfall_reason' => 'CLINIC_DISCOUNT'])->assertCreated()->assertJsonPath('data.commission_amount', 5200);

    $expected = ['amount_collected' => 52000, 'currency' => 'PHP', 'recorded_at' => '2027-03-08T02:00:00Z'];
    $shown = fn (array $headers) => expect(hmo_call('GET', "appointments/{$this->visit}", $headers)->assertOk()->json('data.clinic_payment'))->toBe($expected);
    $shown(session_for($this->patient));
    $shown($this->staff);
    cp_as_doctor($shown);

    $notice = DB::table('notifications')->where('type', 'appointments.visit_updated')->sole();
    expect($notice->notifiable_id)->toBe($this->patient->id)->and($notice->data)->not->toContain('52000', 'Bituin', 'DISCOUNT', 'discount');
    $log = DB::table('audit_logs')->where('action', 'clinic_payments.recorded')->sole();
    expect(array_keys(json_decode($log->changes, true)))->toEqualCanonicalizing(['appointment_id', 'amount_due', 'amount_collected', 'commission_amount', 'shortfall_reason'])
        ->and($log->clinic_id)->toBe($this->clinicId);
});

it('keeps the record and its postings unchangeable in the database, except for one void', function () {
    cp_rate(1000);
    cp_ready();
    cp_record($this->staff)->assertCreated();
    $void = ['voided_at' => now(), 'voided_by' => account(Role::FinanceOfficer)->id, 'void_reason' => 'OTHER'];

    expect(cp_refused(fn () => DB::table('clinic_payments')->update(['amount_collected' => 1])))->toBeTrue()
        ->and(cp_refused(fn () => DB::table('clinic_payments')->delete()))->toBeTrue()
        ->and(cp_refused(fn () => DB::table('clinic_payments')->update([...$void, 'commission_amount' => 0])))->toBeTrue()
        ->and(cp_refused(fn () => DB::table('clinic_payments')->update([...$void, 'voided_by' => $this->staffUser->id])))->toBeTrue()
        ->and(cp_refused(fn () => DB::table('payment_transactions')->update(['amount' => 1])))->toBeTrue();

    DB::table('clinic_payments')->update($void);
    expect(cp_refused(fn () => DB::table('clinic_payments')->update(['voided_at' => null, 'voided_by' => null, 'void_reason' => null])))->toBeTrue();
});
