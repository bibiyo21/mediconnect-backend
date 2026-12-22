<?php

use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Hmo\Services\CoverageDecisions;
use App\Modules\Payments\Exceptions\ClinicPaymentRefused;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/* 7C-1: recording, voiding and completion arriving together on real parallel sessions. */

beforeEach(function () {
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
});

afterEach(fn () => fresh_test_database());

/**
 * An HMO visit the clinic rejected and the patient agreed to pay, now CHECKED_IN after its start, with a 10% rule and a staff member.
 *
 * @return array{0: User, 1: string} the staff member and the appointment id
 */
function clinic_payment_race_world(): array
{
    [$patient, $profile, $card, $slots, $by] = hmo_race_world();
    app(AppointmentBooking::class)->book(app(SlotHolds::class)->hold($slots[0], $profile, $patient)['id'], $patient, $card);
    $check = (string) DB::table('hmo_coverage_checks')->value('id');
    DB::table('hmo_coverage_checks')->update(['status' => 'REJECTED', 'checked_by' => $by, 'checked_at' => now()]);
    app(CoverageDecisions::class)->consentToSelfPay($patient, $check, 65000);
    $visit = Appointment::query()->sole();
    test()->travelTo($visit->starts_at->addMinutes(30));
    DB::table('appointments')->update(['status' => 'CHECKED_IN']);

    $clinic = (string) DB::table('clinic_locations')->where('id', $visit->clinic_location_id)->value('clinic_id');
    DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC', 'scope_id' => $clinic, 'rate_basis_points' => 1000,
        'currency' => 'PHP', 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => '2000-01-01 00:00:00+00']);
    $staff = account(Role::ClinicStaff);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'user_id' => $staff->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()]);

    return [$staff, (string) $visit->id];
}

/** Asserts exactly one racer succeeded; returns the other's exception class and message. */
function cp_race_loser(array $results): array
{
    $lost = array_values(array_filter($results, fn (array $r) => isset($r['error'])));
    expect($lost)->toHaveCount(1);

    return [$lost[0]['error'], $lost[0]['message']];
}

it('records one payment and one posting when two people record the same visit at once', function () {
    [$staff, $visit] = clinic_payment_race_world();
    app(AppointmentActions::class)->complete($visit, $staff);
    $job = fn () => app(ClinicPaymentRecords::class)->record($staff, $visit, 65000, null)->id;

    $results = wi_race([$job, $job]);

    expect(cp_race_loser($results))->toBe([ClinicPaymentRefused::class, 'A payment is already recorded for this visit.'])
        ->and(DB::table('clinic_payments')->count())->toBe(1)
        ->and(DB::table('payment_transactions')->count())->toBe(1);
});

it('reverses once when two officers void the same record at once', function () {
    [$staff, $visit] = clinic_payment_race_world();
    app(AppointmentActions::class)->complete($visit, $staff);
    $id = app(ClinicPaymentRecords::class)->record($staff, $visit, 65000, null)->id;
    [$one, $two] = [account(Role::FinanceOfficer), account(Role::FinanceOfficer)];

    $results = wi_race([
        fn () => app(ClinicPaymentRecords::class)->void($one, $id, 'WRONG_AMOUNT')->id,
        fn () => app(ClinicPaymentRecords::class)->void($two, $id, 'OTHER')->id,
    ]);

    expect(cp_race_loser($results))->toBe([ClinicPaymentRefused::class, 'This record was already voided.'])->and(DB::table('payment_transactions')->where('transaction_type', 'REVERSAL')->count())->toBe(1);
});

it('keeps at most one live record, with matching postings, when a void and a new record arrive at once', function () {
    [$staff, $visit] = clinic_payment_race_world();
    app(AppointmentActions::class)->complete($visit, $staff);
    $id = app(ClinicPaymentRecords::class)->record($staff, $visit, 65000, null)->id;
    $finance = account(Role::FinanceOfficer);

    $outcomes = wi_outcomes(wi_race([
        fn () => app(ClinicPaymentRecords::class)->void($finance, $id, 'WRONG_AMOUNT')->id,
        fn () => app(ClinicPaymentRecords::class)->record($staff, $visit, 30000, 'PARTIAL_PAYMENT')->id,
    ]));

    $live = DB::table('clinic_payments')->whereNull('voided_at')->get();
    $owed = (int) DB::table('financial_ledger')->where('account_type', 'COMMISSION_RECEIVABLE')->sum(DB::raw("CASE direction WHEN 'D' THEN amount ELSE -amount END"));
    expect($outcomes[0])->toBe('ok')->and($live->count())->toBe($outcomes[1] === 'ok' ? 1 : 0)->and($owed)->toBe($outcomes[1] === 'ok' ? 3000 : 0);
});

it('records nothing before the completion it races, and exactly once after it', function () {
    [$staff, $visit] = clinic_payment_race_world();

    $outcomes = wi_outcomes(wi_race([
        fn () => app(AppointmentActions::class)->complete($visit, $staff)->id,
        fn () => app(ClinicPaymentRecords::class)->record($staff, $visit, 65000, null)->id,
    ]));

    expect($outcomes[0])->toBe('ok')->and(Appointment::query()->sole()->status)->toBe('COMPLETED')
        ->and(DB::table('clinic_payments')->count())->toBe($outcomes[1] === 'ok' ? 1 : 0);
});
