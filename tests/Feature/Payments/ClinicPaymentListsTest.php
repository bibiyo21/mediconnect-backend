<?php

use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Increment 7C-2: the clinic payment list, the visits still to record, what each clinic owes and the report figures. Synthetic data only;
 * the world and the cp_* helpers are those of ClinicPaymentTest.
 */

require_once __DIR__.'/ClinicPaymentWorld.php';

beforeEach(function () {
    cp_world($this);
    // A name the doctor ("Dr. Ana Santos") and the clinic ("Santos Family Clinic") do not share.
    foreach ([$this->patient->profile(), DB::table('patient_profiles')->where('user_id', $this->patient->id)] as $names) {
        $names->update(['first_name' => 'Zzpatientfirst', 'last_name' => 'Zzpatientlast']);
    }
});

function cpl_list(array $headers, string $query = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/admin/clinic-payments'.$query, $headers);
}

function cpl_finance(): array
{
    return admin_session(Role::FinanceOfficer, stepUp: false)[1];
}

function cpl_report(array $headers): array
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/admin/reports?from=2027-03-08&to=2027-03-08', $headers)->assertOk()->json('data.money');
}

it('lists live and voided records for Finance, with what the clinic owes on each', function () {
    cp_rate(1000);
    cp_ready();
    $first = cp_record($this->staff)->assertCreated()->json('data.id');
    $finance = cpl_finance();

    cpl_list($finance)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.appointment_id', $this->visit)->assertJsonPath('data.0.clinic.id', $this->clinicId)->assertJsonPath('data.0.location.id', $this->locationId)
        ->assertJsonPath('data.0.doctor.id', $this->doctor->id)->assertJsonPath('data.0.payment.id', $first)->assertJsonPath('data.0.payment.commission_amount', 6500)
        ->assertJsonPath('data.0.missing_group', null);
    cpl_list($finance, '?view=voided')->assertOk()->assertJsonCount(0, 'data');
    cpl_list($finance, '?from=2027-03-09')->assertOk()->assertJsonCount(0, 'data');
    cpl_list($finance, '?from=2027-03-08&to=2027-03-08&clinic_id='.$this->clinicId)->assertOk()->assertJsonCount(1, 'data');
    cpl_list($finance, '?clinic_id='.Str::uuid7())->assertOk()->assertJsonCount(0, 'data');

    cp_void(admin_session(Role::FinanceOfficer)[1], $first)->assertOk();
    cpl_list($finance)->assertOk()->assertJsonCount(0, 'data');
    cpl_list($finance, '?view=voided')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment.void_reason', 'WRONG_AMOUNT');
    // The keys of a row are fixed: no patient, HMO, card or clinical field can be added without failing here.
    $row = ['appointment_id', 'reference_code', 'clinic', 'location', 'doctor', 'starts_at', 'timezone', 'fee_amount', 'currency', 'missing_group', 'payment'];
    $voided = cpl_list($finance, '?view=voided')->json('data.0');
    expect(array_keys($voided))->toEqualCanonicalizing($row)
        ->and(array_keys($voided['payment']))->toEqualCanonicalizing(['id', 'appointment_id', 'amount_due', 'amount_collected', 'currency', 'shortfall_reason', 'commission_amount', 'recorded_at', 'voided_at', 'void_reason']);
    $missing = cpl_list($finance, '?view=missing')->json('data.0');
    expect(array_keys($missing))->toEqualCanonicalizing($row);
    foreach (['?view=voided', '?view=missing', '/balances'] as $path) {
        expect(cpl_list($finance, $path)->getContent())->not->toContain('Zzpatient')->not->toContain('Bituin')->not->toContain('membership');
    }
});

it('shows each visit still to record in its group, until it is recorded', function () {
    $finance = cpl_finance();
    $group = fn () => cpl_list($finance, '?view=missing')->assertOk()->json('data.*.missing_group');

    expect($group())->toBe([]); // failed coverage, no consent, visit still open: nothing to follow up yet
    cp_consent();
    $now = CarbonImmutable::now(); // 10:00, after the 09:00 visit
    $this->travelTo(CarbonImmutable::parse('2027-03-08 09:10', 'Asia/Manila'));
    $finance = cpl_finance();
    expect($group())->toBe([]); // the visit time has not passed yet
    $this->travelTo($now);
    $finance = cpl_finance();
    expect($group())->toBe(['NOT_COMPLETED']);
    $this->travelTo($now);
    $finance = cpl_finance();
    cp_complete();
    cpl_list($finance, '?view=missing')->assertOk()->assertJsonPath('data.0.missing_group', 'NOT_RECORDED')->assertJsonPath('data.0.appointment_id', $this->visit)
        ->assertJsonPath('data.0.fee_amount', 65000)->assertJsonPath('data.0.payment', null)->assertJsonPath('data.0.clinic.id', $this->clinicId);

    DB::table('hmo_coverage_checks')->update(['self_pay_fallback_consent_id' => null]);
    expect($group())->toBe(['NO_CONSENT']);
    DB::table('hmo_coverage_checks')->update(['status' => 'VERIFIED']);
    expect($group())->toBe([]);
});

it('drops a recorded visit from the follow-up list and brings it back after a void', function () {
    cp_ready();
    $finance = cpl_finance();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');
    cpl_list($finance, '?view=missing')->assertOk()->assertJsonCount(0, 'data');

    cp_void(admin_session(Role::FinanceOfficer)[1], $id)->assertOk();
    cpl_list($finance, '?view=missing')->assertOk()->assertJsonCount(1, 'data');
});

it('derives what each clinic owes from the ledger, and drops it after a void', function () {
    cp_rate(1000);
    cp_ready();
    $id = cp_record($this->staff)->assertCreated()->json('data.id');
    $finance = cpl_finance();
    $balances = fn (array $headers, string $query = '') => cpl_list($headers, '/balances'.$query)->assertOk();

    $balances($finance)->assertJsonCount(1, 'data')->assertJsonPath('data.0.clinic.id', $this->clinicId)->assertJsonPath('data.0.commission_owed', 6500)
        ->assertJsonPath('data.0.currency', 'PHP')->assertJsonPath('meta.total', 1);
    $balances($finance, '?clinic_id='.Str::uuid7())->assertJsonCount(0, 'data');
    $balances($this->manager)->assertJsonPath('data.0.commission_owed', 6500);

    cp_void(admin_session(Role::FinanceOfficer)[1], $id)->assertOk();
    $balances($finance)->assertJsonCount(0, 'data');
});

it('shows a clinic manager their own locations only, and refuses everyone without a clinic-wide or global view', function () {
    cp_rate(1000);
    cp_ready();
    cp_record($this->staff)->assertCreated();
    [, , $otherManager] = clinic_with_manager('Reyes Clinic');
    $secondBranch = add_location($this->clinicId, $this->manager);
    [, $branchManager] = clinic_member($this->clinicId, Role::ClinicManager, $secondBranch);

    foreach (['', '?view=missing', '/balances', '?clinic_id='.$this->clinicId, '/balances?clinic_id='.$this->clinicId] as $path) {
        cpl_list($otherManager, $path)->assertOk()->assertJsonCount(0, 'data');
        cpl_list($branchManager, $path)->assertOk()->assertJsonCount(0, 'data');
    }
    cpl_list($this->manager)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.payment.commission_amount', 6500);

    foreach (['', '/balances'] as $path) {
        cpl_list($this->staff, $path)->assertForbidden();
        cpl_list(session_for($this->patient), $path)->assertForbidden();
        cp_as_doctor(fn (array $doctor) => cpl_list($doctor, $path)->assertForbidden());
        app('auth')->forgetGuards();
        $this->flushHeaders()->getJson('/api/v1/admin/clinic-payments'.$path)->assertUnauthorized();
    }
});

it('refuses a bad filter', function (string $query) {
    cpl_list(cpl_finance(), $query)->assertStatus(422);
})->with(['?view=all', '?clinic_id=1', '?from=08-03-2027', '?from=2027-03-09&to=2027-03-08', '?per_page=101']);

it('audits who read which list, with no patient data', function () {
    cp_ready();
    cp_record($this->staff)->assertCreated();
    cpl_list(cpl_finance())->assertOk();
    cpl_list($this->manager, '/balances')->assertOk();

    $rows = DB::table('audit_logs')->where('action', 'clinic_payments.viewed')->orderBy('id')->get()->map(fn ($r) => json_decode($r->changes, true));
    expect($rows)->toHaveCount(2)
        ->and(array_keys($rows[0]))->toEqualCanonicalizing(['list', 'view', 'scope', 'location_ids', 'clinic_id', 'count'])
        ->and(array_keys($rows[1]))->toEqualCanonicalizing(['list', 'scope', 'location_ids', 'clinic_id', 'count'])
        ->and($rows[0])->toMatchArray(['list' => 'records', 'view' => 'recorded', 'scope' => 'GLOBAL', 'count' => 1])
        ->and($rows[1])->toMatchArray(['list' => 'balances', 'scope' => 'CLINIC', 'count' => 0]);
});

it('reports clinic payments apart from captured money, with commission owed, and withholds it from a doctor', function () {
    cp_rate(1000);
    cp_ready();
    $id = cp_record($this->staff, ['amount_collected' => 52000, 'shortfall_reason' => 'LEGAL_DISCOUNT'])->assertCreated()->json('data.id');
    $row = ['currency' => 'PHP', 'count' => 1, 'collected' => 52000, 'commission_owed' => 5200];

    $money = cpl_report(cpl_finance());
    expect($money['captured'])->toBe([])->and($money['clinic_payments'])->toHaveCount(1)->and($money['clinic_payments'][0])->toMatchArray($row);
    expect(cpl_report($this->manager)['clinic_payments'][0])->toMatchArray($row);
    cp_as_doctor(function (array $doctor) {
        expect(cpl_report($doctor)['clinic_payments'][0])->toMatchArray(['collected' => 52000, 'commission_owed' => null, 'commission_owed_formatted' => null]);
    });
    [, , $otherManager] = clinic_with_manager('Reyes Clinic');
    expect(cpl_report($otherManager)['clinic_payments'])->toBe([]);

    cp_void(admin_session(Role::FinanceOfficer)[1], $id)->assertOk();
    expect(cpl_report(cpl_finance())['clinic_payments'])->toBe([]);
});

it('cuts the periods at Manila midnight, dates a void by the day it was made, and pages', function () {
    cp_rate(1000);
    cp_ready();
    $at = function (string $local): array {
        $this->travelTo(CarbonImmutable::parse($local, 'Asia/Manila'));
        app('auth')->forgetGuards();

        return clinic_member($this->clinicId, Role::ClinicStaff)[1];
    };
    $count = fn (string $query): int => (int) cpl_list(cpl_finance(), $query)->assertOk()->json('meta.total');
    $day = fn (string $date, string $view = 'recorded'): int => $count("?view={$view}&from={$date}&to={$date}");

    expect($day('2027-03-08', 'missing'))->toBe(1)->and($day('2027-03-07', 'missing'))->toBe(0)->and($count('?view=missing&from=2027-03-09'))->toBe(0);

    $first = cp_record($at('2027-03-09 00:00'))->assertCreated()->json('data.id');
    expect($day('2027-03-09'))->toBe(1)->and($day('2027-03-08'))->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-04-02 10:00', 'Asia/Manila'));
    cp_void(admin_session(Role::FinanceOfficer)[1], $first)->assertOk();
    expect($day('2027-04-02', 'voided'))->toBe(1)->and($day('2027-03-09', 'voided'))->toBe(0);

    $second = cp_record($at('2027-04-05 23:59'))->assertCreated()->json('data.id');
    expect($day('2027-04-05'))->toBe(1)->and($day('2027-04-06'))->toBe(0);
    // One live and one voided record at the clinic: only the live one is owed.
    cpl_list(cpl_finance(), '/balances')->assertOk()->assertJsonPath('data.0.commission_owed', 6500);

    cp_void(admin_session(Role::FinanceOfficer)[1], $second)->assertOk();
    $finance = cpl_finance();
    $page = fn (int $n): string => (string) cpl_list($finance, "?view=voided&per_page=1&page={$n}")->assertOk()->assertJsonPath('meta.total', 2)->json('data.0.payment.id');
    expect($page(1))->toBe($second)->and($page(2))->toBe($first);
});

it('leaves visits that did not happen or had no fee off the follow-up list', function (array $change) {
    cp_consent();
    cp_complete();
    $finance = cpl_finance();
    cpl_list($finance, '?view=missing')->assertOk()->assertJsonCount(1, 'data');

    DB::table('appointments')->where('id', $this->visit)->update($change);
    cpl_list($finance, '?view=missing')->assertOk()->assertJsonCount(0, 'data');
})->with([
    'cancelled' => [['status' => 'CANCELLED']],
    'no-show' => [['status' => 'NO_SHOW']],
    'no fee' => [['fee_amount' => 0]],
]);

it('opens the lists to the global roles with payments.view, and not to a medical administrator', function () {
    foreach ([Role::Admin, Role::SupportAgent, Role::SuperAdmin] as $role) {
        $headers = admin_session($role, stepUp: false)[1];
        cpl_list($headers)->assertOk();
        cpl_list($headers, '/balances')->assertOk();
    }
    $headers = admin_session(Role::MedicalAdmin, stepUp: false)[1];
    cpl_list($headers)->assertForbidden();
    cpl_list($headers, '/balances')->assertForbidden();
});
