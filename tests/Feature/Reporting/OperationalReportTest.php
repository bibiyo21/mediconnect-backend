<?php

use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Payments\Models\Refund;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/* GET /admin/reports: aggregates only, scoped by rbac-permissions.md §5, dated in Asia/Manila days. All data is synthetic. */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
    [$this->clinicId, $this->locationA, $manager] = clinic_with_manager();
    $this->managerHeaders = $manager;
    $this->locationB = add_location($this->clinicId, $manager);
    [$this->doctor, $this->doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    [$this->otherDoctor] = verified_doctor('7654321', 'ACTIVE');
    assign($this->clinicId, $this->locationA, $manager, $this->doctorHeaders);
    $this->service = $this->postJson('/api/v1/doctors/me/services', in_person($this->locationA, 65000), $this->doctorHeaders)->assertCreated()->json('data.id');
    $this->mode = $this->putJson("/api/v1/doctors/me/services/{$this->service}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    app('auth')->forgetGuards();
    $this->patientId = PatientProfile::factory()->create()->id;
    $this->slot = 0;
});

function report_at(string $manila): string
{
    return CarbonImmutable::parse($manila, 'Asia/Manila')->utc()->toDateTimeString().'+00';
}

/** A booking made at a Manila time, with its history; returns its id. */
function report_booking(string $doctorId, ?string $locationId, string $status, string $madeAt = '2027-03-02 12:00', bool $confirmed = false): string
{
    $id = (string) Str::uuid7();
    $starts = CarbonImmutable::parse('2027-04-01 00:00', 'UTC')->addHours(++test()->slot);
    DB::table('appointments')->insert([
        'id' => $id, 'reference_code' => 'MC-'.Str::upper(Str::random(6)), 'patient_profile_id' => test()->patientId,
        'booked_by_user_id' => test()->doctor->user_id, 'doctor_profile_id' => $doctorId, 'clinic_location_id' => $locationId,
        'doctor_service_id' => test()->service, 'doctor_service_mode_id' => test()->mode,
        'consultation_type' => $locationId === null ? 'ONLINE' : 'IN_PERSON', 'starts_at' => $starts, 'ends_at' => $starts->addMinutes(20),
        'timezone' => 'Asia/Manila', 'status' => $status, 'payer_type' => 'SELF_PAY', 'fee_amount' => 65000,
        'created_at' => report_at($madeAt), 'updated_at' => report_at($madeAt),
    ]);
    foreach (array_unique($confirmed ? ['CONFIRMED', $status] : [$status]) as $to) {
        DB::table('appointment_status_history')->insert(['appointment_id' => $id, 'to_status' => $to, 'actor_type' => 'SYSTEM']);
    }

    return $id;
}

function report_payment(string $appointmentId, int $amount, ?string $paidAt = '2027-03-02 12:05'): string
{
    $id = (string) Str::uuid7();
    DB::table('payments')->insert([
        'id' => $id, 'payable_type' => 'APPOINTMENT', 'payable_id' => $appointmentId, 'payer_user_id' => test()->doctor->user_id,
        'provider' => 'fake', 'method' => 'GCASH', 'amount' => $amount, 'currency' => 'PHP',
        'status' => $paidAt === null ? 'FAILED' : 'PAID', 'paid_at' => $paidAt === null ? null : report_at($paidAt),
        'expires_at' => report_at('2027-03-02 13:00'),
    ]);

    return $id;
}

function report_refund(string $paymentId, int $amount, string $status, string $requestedAt = '2027-03-02 14:00'): void
{
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid7(), 'payment_id' => $paymentId, 'amount' => $amount, 'currency' => 'PHP',
        // A system refund needs no approver, so any state can be inserted; a REQUESTED one is a cancellation's.
        'reason_code' => $status === 'REQUESTED' ? 'PATIENT_CANCELLATION' : 'LATE_PAYMENT_SLOT_LOST', 'status' => $status, 'created_at' => report_at($requestedAt), 'updated_at' => report_at($requestedAt),
    ]);
}

/** Four bookings: doctor at A, doctor online, other doctor at B, other doctor online. Amounts are distinct powers of ten. */
function report_world(): void
{
    $t = test();
    $a = report_booking($t->doctor->id, $t->locationA, 'COMPLETED', confirmed: true);
    $online = report_booking($t->doctor->id, null, 'CANCELLED', confirmed: true);
    $b = report_booking($t->otherDoctor->id, $t->locationB, 'CONFIRMED');
    $other = report_booking($t->otherDoctor->id, null, 'EXPIRED');
    report_payment($a, 100);
    report_refund(report_payment($online, 1000), 400, 'SUCCEEDED');
    report_refund(report_payment($b, 10000), 4000, 'REQUESTED');
    report_payment($other, 100000, null); // never captured
}

function get_report(array $headers, string $from = '2027-03-01', string $to = '2027-03-03'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/admin/reports?from={$from}&to={$to}", $headers);
}

it('gives platform finance and admin roles everything, with money', function (Role $role) {
    report_world();

    $data = get_report(session_for(account($role)))->assertOk()->json('data');

    expect($data['scope'])->toBe('GLOBAL')
        ->and($data['period'])->toBe(['from' => '2027-03-01', 'to' => '2027-03-03', 'timezone' => 'Asia/Manila'])
        ->and($data['bookings']['total'])->toBe(4)
        ->and($data['bookings']['reached_confirmed'])->toBe(3)
        ->and($data['bookings']['by_status'])->toMatchArray(['COMPLETED' => 1, 'CANCELLED' => 1, 'CONFIRMED' => 1, 'EXPIRED' => 1, 'NO_SHOW' => 0])
        ->and($data['money'])->toBe([
            'captured' => [['currency' => 'PHP', 'count' => 3, 'amount' => 11100, 'formatted' => '₱111.00']],
            'refunds' => [
                ['status' => 'REQUESTED', 'currency' => 'PHP', 'count' => 1, 'amount' => 4000, 'formatted' => '₱40.00'],
                ['status' => 'SUCCEEDED', 'currency' => 'PHP', 'count' => 1, 'amount' => 400, 'formatted' => '₱4.00'],
            ],
            'outside_books' => [],
            'clinic_payments' => [],
        ]);
})->with([Role::SuperAdmin, Role::Admin, Role::FinanceOfficer]);

it('withholds money from platform roles without payments.view', function (Role $role) {
    report_world();

    get_report(session_for(account($role)))->assertOk()
        ->assertJsonPath('data.scope', 'GLOBAL')->assertJsonPath('data.bookings.total', 4)->assertJsonPath('data.money', null);
})->with([Role::MedicalAdmin, Role::Moderator]);

it('does not turn a clinic-scoped payments.view into platform money', function () {
    report_world();
    $user = account(Role::MedicalAdmin);
    app(AssignsRoles::class)->assign($user, Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $user->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => now()]);

    get_report(session_for($user->refresh()))->assertOk()->assertJsonPath('data.scope', 'GLOBAL')->assertJsonPath('data.money', null);
});

it('gives a doctor only their own bookings and money', function () {
    report_world();

    $data = get_report($this->doctorHeaders)->assertOk()->json('data');

    expect($data['scope'])->toBe('OWN')
        ->and($data['bookings']['total'])->toBe(2)
        ->and($data['money']['captured'])->toBe([['currency' => 'PHP', 'count' => 2, 'amount' => 1100, 'formatted' => '₱11.00']])
        ->and($data['money']['refunds'])->toBe([['status' => 'SUCCEEDED', 'currency' => 'PHP', 'count' => 1, 'amount' => 400, 'formatted' => '₱4.00']]);
});

it('gives a clinic manager only the locations their membership covers, never online bookings', function () {
    report_world();

    // Clinic-wide: A and B.
    $all = get_report($this->managerHeaders)->assertOk()->json('data');
    // Restricted to B.
    [, $restricted] = clinic_member($this->clinicId, Role::ClinicManager, $this->locationB);
    $b = get_report($restricted)->assertOk()->json('data');
    // A manager of another clinic.
    [, , $stranger] = clinic_with_manager('Reyes Clinic');
    $none = get_report($stranger)->assertOk()->json('data');

    expect($all['scope'])->toBe('OWN')
        ->and($all['bookings']['total'])->toBe(2)
        ->and($all['money']['captured'][0]['amount'])->toBe(10100)
        ->and($b['bookings']['total'])->toBe(1)
        ->and($b['money']['captured'][0]['amount'])->toBe(10000)
        ->and($b['money']['refunds'][0]['amount'])->toBe(4000)
        ->and($none['bookings']['total'])->toBe(0)
        ->and($none['money'])->toBe(['captured' => [], 'refunds' => [], 'outside_books' => [], 'clinic_payments' => []]);
});

it('does not count a clinic where the manager is only staff', function () {
    report_world();
    [$otherClinic] = clinic_with_manager('Reyes Clinic');
    $user = account(Role::ClinicManager);
    app(AssignsRoles::class)->assign($user, Role::ClinicStaff);
    foreach ([[$otherClinic, 'CLINIC_MANAGER'], [$this->clinicId, 'CLINIC_STAFF']] as [$clinic, $role]) {
        DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'user_id' => $user->id, 'member_role' => $role, 'status' => 'ACTIVE', 'joined_at' => now()]);
    }

    get_report(session_for($user->refresh()))->assertOk()->assertJsonPath('data.bookings.total', 0);
});

it('refuses a scoped caller with nothing to report on', function () {
    [, $removed] = clinic_member($this->clinicId, Role::ClinicManager, status: 'REMOVED');
    get_report($removed)->assertForbidden()->assertJsonPath('success', false);

    get_report(session_for(account(Role::Doctor)))->assertForbidden(); // no doctor profile
});

it('refuses roles without reports.view and anonymous callers', function (Role $role) {
    $headers = $role === Role::ClinicStaff ? clinic_member($this->clinicId, $role)[1] : session_for(account($role));

    get_report($headers)->assertForbidden()->assertJsonPath('success', false);
    get_report([])->assertUnauthorized();
})->with([Role::Patient, Role::ClinicStaff, Role::SupportAgent]);

it('requires MFA of a privileged caller', function () {
    get_report(signed_in(account(Role::Admin)))->assertUnauthorized()->assertJsonPath('code', 'MFA_REQUIRED');
});

it('dates every figure by Asia/Manila days', function () {
    // Inside 1 March: from 00:00 to 23:59:59 Manila (28 Feb 16:00 to 1 Mar 15:59:59 UTC). Outside: one second either side.
    foreach (['2027-02-28 23:59:59' => 1, '2027-03-01 00:00:00' => 10, '2027-03-01 23:59:59' => 100, '2027-03-02 00:00:00' => 1000] as $at => $amount) {
        $booking = report_booking($this->doctor->id, $this->locationA, 'CONFIRMED', $at);
        report_refund(report_payment($booking, $amount, $at), $amount, 'SUCCEEDED', $at);
    }

    $data = get_report(session_for(account(Role::FinanceOfficer)), '2027-03-01', '2027-03-01')->assertOk()->json('data');

    expect($data['bookings']['total'])->toBe(2)
        ->and($data['money']['captured'])->toBe([['currency' => 'PHP', 'count' => 2, 'amount' => 110, 'formatted' => '₱1.10']])
        ->and($data['money']['refunds'][0]['amount'])->toBe(110);
});

it('accepts 92 days and refuses longer, reversed or malformed periods', function () {
    $headers = session_for(account(Role::Admin));

    get_report($headers, '2027-01-01', '2027-04-02')->assertOk(); // 92 days, both ends included
    get_report($headers, '2027-01-01', '2027-04-03')->assertUnprocessable()->assertJsonValidationErrorFor('to');
    get_report($headers, '2027-03-02', '2027-03-01')->assertUnprocessable()->assertJsonValidationErrorFor('to');
    get_report($headers, '2027-3-1', '2027-03-01T00:00:00Z')->assertUnprocessable()->assertJsonValidationErrorFor('from')->assertJsonValidationErrorFor('to');
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/admin/reports', $headers)->assertUnprocessable()->assertJsonValidationErrorFor('from');
    get_report($headers, 'x', 'y')->assertUnprocessable();
});

it('refuses dates that do not exist', function (string $from, string $to) {
    get_report(session_for(account(Role::Admin)), $from, $to)->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
})->with([
    'no 30 February' => ['2027-02-30', '2027-02-30'],
    'no 29 February in a common year' => ['2027-02-29', '2027-02-29'],
    'no 31 April' => ['2027-04-31', '2027-04-31'],
    'no month 13' => ['2027-13-01', '2027-13-01'],
    'no day 0' => ['2027-03-00', '2027-03-00'],
]);

it('accepts 29 February in a leap year', function () {
    get_report(session_for(account(Role::Admin)), '2028-02-29', '2028-02-29')->assertOk();
});

it('answers an empty period with zeros and empty money lists, not null', function () {
    report_world();

    $data = get_report(session_for(account(Role::FinanceOfficer)), '2027-01-01', '2027-01-07')->assertOk()->json('data');

    expect($data['bookings']['total'])->toBe(0)
        ->and($data['bookings']['reached_confirmed'])->toBe(0)
        ->and(array_sum($data['bookings']['by_status']))->toBe(0)
        ->and(count($data['bookings']['by_status']))->toBe(10)
        ->and($data['money'])->toBe(['captured' => [], 'refunds' => [], 'outside_books' => [], 'clinic_payments' => []]);
});

it('counts a booking made exactly at the start of the period and not one at its end', function () {
    report_booking($this->doctor->id, $this->locationA, 'CONFIRMED', '2027-03-01 00:00:00');   // first instant: in
    report_booking($this->doctor->id, $this->locationA, 'CONFIRMED', '2027-03-04 00:00:00');   // first instant after `to`: out

    get_report(session_for(account(Role::Admin)), '2027-03-01', '2027-03-03')->assertOk()->assertJsonPath('data.bookings.total', 1);
    get_report(session_for(account(Role::Admin)), '2027-03-04', '2027-03-04')->assertOk()->assertJsonPath('data.bookings.total', 1);
});

it('groups money by currency and keeps each currency apart', function () {
    $usd = report_booking($this->doctor->id, $this->locationA, 'COMPLETED');
    $php = report_booking($this->doctor->id, $this->locationA, 'COMPLETED');
    report_payment($php, 150000);
    $paymentId = report_payment($usd, 2500);
    DB::table('payments')->where('id', $paymentId)->update(['currency' => 'USD']);

    $money = get_report(session_for(account(Role::FinanceOfficer)))->assertOk()->json('data.money');

    expect($money['captured'])->toBe([
        ['currency' => 'PHP', 'count' => 1, 'amount' => 150000, 'formatted' => '₱1,500.00'],
        ['currency' => 'USD', 'count' => 1, 'amount' => 2500, 'formatted' => 'USD 25.00'],
    ]);
});

it('sums large amounts as integers without overflow into floats', function () {
    $a = report_booking($this->doctor->id, $this->locationA, 'COMPLETED');
    $b = report_booking($this->doctor->id, $this->locationA, 'COMPLETED');
    report_payment($a, 4_000_000_000_000);
    report_payment($b, 4_000_000_000_001);

    $row = get_report(session_for(account(Role::Admin)))->assertOk()->json('data.money.captured.0');

    expect($row['amount'])->toBe(8_000_000_000_001)->and($row['count'])->toBe(2);
});

it('reports a full 92-day range with data spread across it', function () {
    foreach ([0, 30, 60, 91] as $offset) {
        $at = CarbonImmutable::parse('2027-01-01 09:00', 'Asia/Manila')->addDays($offset)->format('Y-m-d H:i:s');
        report_payment(report_booking($this->doctor->id, $this->locationA, 'COMPLETED', $at), 100, $at);
    }

    $data = get_report(session_for(account(Role::Admin)), '2027-01-01', '2027-04-02')->assertOk()->json('data');

    expect($data['bookings']['total'])->toBe(4)->and($data['money']['captured'][0]['amount'])->toBe(400);
});

it('does not add the clinic and doctor scopes of a caller with both twice, nor widen either', function () {
    report_world();
    $user = $this->doctor->user;
    app(AssignsRoles::class)->assign($user, Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $user->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => now()]);

    // Own doctor bookings (A, online) plus location A and B of the clinic: the other doctor's booking at B joins, their online one does not.
    $data = get_report(session_for($user->refresh()))->assertOk()->json('data');

    expect($data['scope'])->toBe('OWN')->and($data['bookings']['total'])->toBe(3);
});

it('withholds money from a patient who also holds a platform reports role', function () {
    report_world();
    $user = account(Role::Moderator);
    app(AssignsRoles::class)->assign($user, Role::Patient);

    get_report(session_for($user->refresh()))->assertOk()->assertJsonPath('data.scope', 'GLOBAL')->assertJsonPath('data.money', null);
});

it('keeps a support agent who is also a clinic manager inside the clinic scope', function () {
    report_world();
    $user = account(Role::SupportAgent);
    app(AssignsRoles::class)->assign($user, Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $this->clinicId, 'user_id' => $user->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => now()]);

    $data = get_report(session_for($user->refresh()))->assertOk()->json('data');

    expect($data['scope'])->toBe('OWN')->and($data['bookings']['total'])->toBe(2)->and($data['money']['captured'][0]['amount'])->toBe(10100);
});

it('has the indexes the report filters on', function () {
    $names = DB::table('pg_indexes')->whereIn('indexname', ['ix_appointments_created_at', 'ix_payments_paid_at', 'ix_refunds_created_at'])->pluck('indexname')->all();

    expect($names)->toHaveCount(3);
});

it('returns no identifiers', function () {
    report_world();
    $body = get_report(session_for(account(Role::Admin)))->assertOk()->getContent();

    expect(preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|MC-[A-Z0-9]{6}/i', (string) json_encode(json_decode((string) $body)->data)))->toBe(0);
});

it('counts and sums what is outside the books, per currency and without identifiers, in one query however many (review 6P-8 m-4)', function () {
    report_world();
    $headers = session_for(account(Role::FinanceOfficer));
    $ids = DB::table('refunds')->orderBy('id')->pluck('id');
    $handle = fn (string $id, array $columns) => DB::table('refunds')->where('id', $id)->update(['handled_outside_at' => now()] + $columns);
    $queries = function () use ($headers) {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        get_report($headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $handle($ids[0], ['returns_seen' => 0b110]);
    $first = DB::table('refunds')->where('id', $ids[0])->first();
    $queries(); // warm-up: the first request also fills caches
    $one = $queries();
    app('auth')->forgetGuards();
    $data = get_report($headers)->assertOk()->json('data.money.outside_books');
    expect($data)->toHaveCount(1)->and($data[0])->toMatchArray(['currency' => 'PHP', 'count' => 1, 'amount' => (int) $first->amount])
        ->and(array_keys($data[0]))->toBe(['currency', 'count', 'amount', 'formatted']);

    $handle($ids[1], ['reason_code' => 'SERVICE_ISSUE', 'reason_note' => 'AMOUNT_MISMATCH', 'status' => 'REQUESTED', 'amount' => 0, 'handled_amount' => 500, 'handled_currency' => '', 'reported_amount' => 900, 'reported_currency' => '']);
    app('auth')->forgetGuards();
    expect(get_report($headers)->json('data.money.outside_books.0'))->toBe(['currency' => '', 'count' => 1, 'amount' => 500, 'formatted' => null])
        ->and($queries())->toBe($one);
});

it('leaves out a handled refund without recorded returns, as the refund itself does (review 6P-9 n-1)', function () {
    report_world();
    $id = DB::table('refunds')->orderBy('id')->value('id');
    DB::table('refunds')->where('id', $id)->update(['handled_outside_at' => now()]);

    expect(Refund::query()->findOrFail($id)->outsideBooks())->toBeNull()
        ->and(get_report(session_for(account(Role::FinanceOfficer)))->assertOk()->json('data.money.outside_books'))->toBe([]);
});
