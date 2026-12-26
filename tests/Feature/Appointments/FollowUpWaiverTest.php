<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Payments\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 11 (docs/decisions/booking-fees-design.md section 5): a follow-up pays a reduced reservation fee, or none, when the
 * records show a completed earlier visit. Behind the increment 5 switch. The clinic asks for a deductible 200.00 of a 650.00 visit.
 */

const FOLLOWUP_FEE = ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true];

const WAIVED_BY_DOCTOR = ['followup_rule' => 'WAIVED', 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'DOCTOR'];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $this->manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $this->doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $this->manager, $this->doctorHeaders);
    $mode = function (array $service): string {
        app('auth')->forgetGuards();
        $id = $this->postJson('/api/v1/doctors/me/services', $service, $this->doctorHeaders)->assertCreated()->json('data.id');

        return $this->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    };
    $first = $mode(in_person($this->locationId, 65000));
    $follow = $mode([...in_person($this->locationId, 65000, 'Follow-up'), 'is_follow_up' => true]);
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($first, '09:00', '12:00'), $shift($follow, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $slots = fn (string $mode) => DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->where('doctor_service_mode_id', $mode)->orderBy('starts_at')->pluck('id')->all();
    $this->slots = $slots($first);
    $this->followSlots = $slots($follow);
    $this->newStart = CarbonImmutable::parse((string) DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('starts_at'));
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
});

function fu_policy(array $values = []): string
{
    DB::table('scheduling_policies')->insert(['id' => $id = (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId,
        'effective_from' => '2027-01-01 00:00:00+00', ...FOLLOWUP_FEE, ...$values]);

    return $id;
}

function fu_hold(string $slotId, ?array $headers = null, ?string $patientId = null): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId, ...($patientId === null ? [] : ['patient_profile_id' => $patientId])],
        [...($headers ?? test()->headers), 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

/** @return array<string, mixed> */
function fu_terms(string $hold, string $query = ''): array
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms{$query}", test()->headers)->assertOk()->json('data');
}

/** @param array<string, mixed> $body */
function fu_book(string $hold, array $body = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', ...$body], [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/**
 * An earlier visit of the patient: booked through the API with no clinic settings yet, then moved into the past. It ended `$endedBefore`
 * days before the start of the first new slot.
 *
 * @param  array<string, mixed>  $changes
 */
function fu_visit(int $endedBefore = 10, array $changes = []): string
{
    $hold = fu_hold(test()->slots[6]);
    $id = fu_book($hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => fu_terms($hold)['terms_hash']])->assertCreated()->json('data.id');
    $ends = test()->newStart->subDays($endedBefore);
    DB::table('appointments')->where('id', $id)->update(['status' => 'COMPLETED', 'starts_at' => $ends->subMinutes(20), 'ends_at' => $ends, ...$changes]);

    return $id;
}

/** @return array{fee: int, reduction: int, choices: list<string>} */
function fu_offer(?int $slot = null, bool $followUpService = false): array
{
    $data = fu_terms(fu_hold(($followUpService ? test()->followSlots : test()->slots)[$slot ?? 0]));

    return ['fee' => $data['reservation_fee']['amount'], 'reduction' => $data['follow_up_reduction']['amount'], 'choices' => array_column($data['payment_options'], 'choice')];
}

const STANDARD_OFFER = ['fee' => 20000, 'reduction' => 0, 'choices' => ['RESERVATION_FEE', 'FULL_ONLINE']];

const WAIVED_OFFER = ['fee' => 0, 'reduction' => 20000, 'choices' => ['CLINIC', 'FULL_ONLINE']];

function fu_other_doctor(): string
{
    return (string) verified_doctor('0765432', 'ACTIVE')[0]->id;
}

it('waives the fee of a patient with a completed earlier visit, and records the waiver and its proof', function () {
    $visit = fu_visit();
    $policy = fu_policy(WAIVED_BY_DOCTOR);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['reservation_fee']['amount'])->toBe(0)->and($terms['follow_up_reduction'])->toBe(['amount' => 20000, 'currency' => 'PHP'])
        ->and(array_column($terms['payment_options'], 'choice'))->toBe(['CLINIC', 'FULL_ONLINE']);

    $id = fu_book($hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $terms['terms_hash']])->assertCreated()->assertJsonPath('data.status', 'CONFIRMED')->json('data.id');

    expect((array) DB::table('appointment_terms')->where('appointment_id', $id)->sole())
        ->toMatchArray(['reservation_fee' => 0, 'total_due' => 65000, 'online_due' => 0, 'followup_proof_appointment_id' => $visit])
        ->and((array) DB::table('reservation_fee_waivers')->sole())
        ->toMatchArray(['appointment_id' => $id, 'source' => 'POLICY', 'amount_waived' => 20000, 'reason_code' => 'FOLLOW_UP', 'policy_id' => $policy, 'authorized_by' => null]);
    $audit = DB::table('audit_logs')->where('action', 'appointments.fee_waived')->sole();
    expect($audit->subject_id)->toBe($id)->and($audit->clinic_id)->toBe($this->clinicId)
        ->and(json_decode((string) $audit->changes, true))->toBe(['source' => 'POLICY', 'reason_code' => 'FOLLOW_UP', 'amount_waived' => 20000]);
});

it('takes a reduced fee, which is still paid online', function () {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'followup_rule' => 'REDUCED', 'followup_basis_points' => 2500]);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['reservation_fee']['amount'])->toBe(5000)->and($terms['follow_up_reduction']['amount'])->toBe(15000)
        ->and(array_column($terms['payment_options'], 'choice'))->toBe(['RESERVATION_FEE', 'FULL_ONLINE']);

    fu_book($hold, ['accepted_terms' => $terms['terms_hash']])->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');

    expect((array) DB::table('appointment_terms')->where('reservation_fee', 5000)->sole())->toMatchArray(['online_due' => 65000])
        ->and(DB::table('reservation_fee_waivers')->value('amount_waived'))->toBe(15000);
});

it('asks the standard fee when the patient has no earlier visit', function () {
    fu_policy(WAIVED_BY_DOCTOR);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['reservation_fee']['amount'])->toBe(20000)->and($terms['follow_up_reduction']['amount'])->toBe(0);

    fu_book($hold, ['accepted_terms' => $terms['terms_hash']])->assertCreated();

    expect(DB::table('appointment_terms')->value('followup_proof_appointment_id'))->toBeNull()->and(DB::table('reservation_fee_waivers')->count())->toBe(0);
});

it('asks the standard fee when the earlier visit does not prove a follow-up', function (Closure $visit, array $rule) {
    $visit();
    fu_policy([...WAIVED_BY_DOCTOR, ...$rule]);

    expect(fu_offer())->toBe(STANDARD_OFFER);
})->with([
    'it ended before the period' => [fn () => fu_visit(31), ['followup_window_days' => 30]],
    'it was with another doctor' => [fn () => fu_visit(changes: ['doctor_profile_id' => fu_other_doctor()]), []],
    'it was at another clinic, and the clinic counts its own' => [fn () => fu_visit(changes: ['clinic_location_id' => clinic_with_manager('Reyes Clinic')[1]]), ['followup_scope' => 'CLINIC']],
    'it was cancelled' => [fn () => fu_visit(changes: ['status' => 'CANCELLED']), []],
    'the patient did not come' => [fn () => fu_visit(changes: ['status' => 'NO_SHOW']), []],
    'it is only booked' => [fn () => fu_visit(changes: ['status' => 'CONFIRMED']), []],
]);

it('counts the visits the clinic\'s rule names', function (Closure $visit, array $rule) {
    $visit();
    fu_policy([...WAIVED_BY_DOCTOR, ...$rule]);

    expect(fu_offer())->toBe(WAIVED_OFFER);
})->with([
    'the last day of the period' => [fn () => fu_visit(30), ['followup_window_days' => 30]],
    'any time ago without a period' => [fn () => fu_visit(400), []],
    'the same doctor at another clinic' => [fn () => fu_visit(changes: ['clinic_location_id' => clinic_with_manager('Reyes Clinic')[1]]), []],
    'another doctor of the same clinic' => [fn () => fu_visit(changes: ['doctor_profile_id' => fu_other_doctor()]), ['followup_scope' => 'CLINIC']],
    'another branch of the same clinic' => [fn () => fu_visit(changes: ['clinic_location_id' => add_location(test()->clinicId, test()->manager), 'doctor_profile_id' => fu_other_doctor()]), ['followup_scope' => 'CLINIC']],
]);

it('counts only the patient\'s own visits', function () {
    fu_visit();
    fu_policy(WAIVED_BY_DOCTOR);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Cruz', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated();
    $child = (string) DB::table('dependents')->value('dependent_patient_profile_id');

    expect(fu_terms(fu_hold($this->slots[0], patientId: $child))['follow_up_reduction']['amount'])->toBe(0);
});

it('applies to follow-up services only, or to any service, as the rule says', function () {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'followup_applies_to' => 'FOLLOW_UP_SERVICES']);

    expect(fu_offer())->toBe(STANDARD_OFFER)->and(fu_offer(followUpService: true))->toBe(WAIVED_OFFER);
});

it('takes nothing off under a standard rule, or for an HMO visit', function () {
    fu_visit();
    fu_policy(['followup_rule' => 'STANDARD']);
    expect(fu_offer())->toBe(STANDARD_OFFER);
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->delete();
    fu_policy(WAIVED_BY_DOCTOR);

    expect(fu_terms(fu_hold($this->slots[1]), '?payer_type=HMO')['follow_up_reduction']['amount'])->toBe(0);
});

it('lets a waived fee that would have been charged on top open paying at the clinic', function () {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'reservation_fee_deductible' => false]);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['total_due']['amount'])->toBe(65000)->and($terms['follow_up_reduction']['amount'])->toBe(20000)
        ->and(array_column($terms['payment_options'], 'choice'))->toBe(['CLINIC', 'FULL_ONLINE']);

    fu_book($hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => $terms['terms_hash']])->assertCreated();

    expect(DB::table('reservation_fee_waivers')->value('amount_waived'))->toBe(20000);
});

it('records nothing for a fee on top that is only reduced: it cannot be charged and still closes the desk', function () {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'reservation_fee_deductible' => false]);

    expect(fu_offer())->toBe(['fee' => 0, 'reduction' => 0, 'choices' => ['FULL_ONLINE']]);
});

it('asks for the terms to be read again when a visit is completed in between', function () {
    $visit = fu_visit(changes: ['status' => 'CHECKED_IN']);
    fu_policy(WAIVED_BY_DOCTOR);
    $hold = fu_hold($this->slots[0]);
    $hash = fu_terms($hold)['terms_hash'];
    DB::table('appointments')->where('id', $visit)->update(['status' => 'COMPLETED']);

    fu_book($hold, ['accepted_terms' => $hash])->assertStatus(409)->assertJsonPath('reason_code', 'terms_changed');
    fu_book($hold, ['accepted_terms' => fu_terms($hold)['terms_hash']])->assertCreated();

    expect(DB::table('reservation_fee_waivers')->count())->toBe(1);
});

it('records no waiver while the switch is off', function () {
    fu_visit();
    fu_policy(WAIVED_BY_DOCTOR);
    app(Settings::class)->set('booking.clinic_settings_enabled', false);

    fu_book(fu_hold($this->slots[0]))->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');

    expect(DB::table('appointment_terms')->count())->toBe(1)->and(DB::table('reservation_fee_waivers')->count())->toBe(0);
});

it('counts the period in whole days of the clinic\'s time zone (review book11 F-1)', function (string $ended, array $offer) {
    // The new visit is later in the day on Monday 8 March; the period is 7 days, so its first day is Monday 1 March in Manila.
    $ends = CarbonImmutable::parse($ended, 'Asia/Manila')->utc();
    fu_visit(changes: ['starts_at' => $ends->subMinutes(20), 'ends_at' => $ends]);
    fu_policy([...WAIVED_BY_DOCTOR, 'followup_window_days' => 7]);

    expect(fu_offer(5))->toBe($offer);
})->with([
    'earlier that day than the new time' => ['2027-03-01 09:20', WAIVED_OFFER],
    'just after midnight of the first day' => ['2027-03-01 00:10', WAIVED_OFFER],
    'the evening before the first day' => ['2027-02-28 23:50', STANDARD_OFFER],
]);

it('records no waiver where the ways to pay and their amounts are the same without it (review book11 F-2)', function (array $rule) {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'pay_at_clinic' => false, ...$rule]);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['reservation_fee']['amount'])->toBe(20000)->and($terms['follow_up_reduction']['amount'])->toBe(0)
        ->and(array_column($terms['payment_options'], 'choice'))->toBe(['FULL_ONLINE']);

    $id = fu_book($hold, ['accepted_terms' => $terms['terms_hash']])->assertCreated()->json('data.id');

    expect(DB::table('appointment_terms')->where('appointment_id', $id)->value('followup_proof_appointment_id'))->toBeNull()
        ->and(DB::table('reservation_fee_waivers')->count())->toBe(0);
})->with([
    'waived, online payment only' => [[]],
    'reduced, online payment only' => [['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]],
]);

it('keeps a waiver unchangeable and refuses impossible ones, by direct SQL', function () {
    $visit = fu_visit();
    fu_policy(WAIVED_BY_DOCTOR);
    $hold = fu_hold($this->slots[0]);
    $id = fu_book($hold, ['payment_choice' => 'CLINIC', 'accepted_terms' => fu_terms($hold)['terms_hash']])->assertCreated()->json('data.id');
    $row = (array) DB::table('reservation_fee_waivers')->sole();
    $refused = function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return 'accepted';
    };

    expect($refused(fn () => DB::table('reservation_fee_waivers')->update(['amount_waived' => 1])))->not->toBe('accepted')
        ->and($refused(fn () => DB::table('reservation_fee_waivers')->delete()))->not->toBe('accepted')
        ->and($refused(fn () => DB::table('reservation_fee_waivers')->insert($row)))->toContain('reservation_fee_waivers_pkey');
    foreach ([['amount_waived' => 0], ['source' => 'OTHER'], ['source' => 'STAFF'], ['reason_code' => '']] as $wrong) {
        expect($refused(fn () => DB::table('reservation_fee_waivers')->insert([...$row, 'appointment_id' => $visit, ...$wrong])))->toContain('reservation_fee_waivers_values_check');
    }
    expect($refused(fn () => DB::table('reservation_fee_waivers')->insert([...$row, 'appointment_id' => $visit])))->toBe('accepted')
        ->and($refused(fn () => DB::table('appointment_terms')->insert([...(array) DB::table('appointment_terms')->where('appointment_id', $id)->sole(),
            'appointment_id' => $visit, 'followup_proof_appointment_id' => $visit])))->not->toBe('accepted');
});

it('refuses a follow-up visit too close for the clinic to approve, as anyone\'s, whatever its rule takes off (HAG-169)', function (array $rule) {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, ...$rule, 'approval_mode' => 'MANUAL']);
    // 09:00 on Monday, the clinic open from 08:00: with an hour of notice it has no open hour left to answer.
    $this->travelTo($this->newStart->subMinutes(63));
    $this->headers = session_for($this->patient);
    $hold = fu_hold($this->slots[0]);

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/availability/holds/{$hold}/terms", $this->headers)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('reservation_fee_waivers')->count())->toBe(0);
})->with(['waived' => [[]], 'reduced' => [['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]]]);

it('keeps of a late cancel no more than the reduced fee the patient accepted (booking fees increment 10)', function () {
    fu_visit();
    fu_policy([...WAIVED_BY_DOCTOR, 'followup_rule' => 'REDUCED', 'followup_basis_points' => 2500]);
    $hold = fu_hold($this->slots[0]);
    $terms = fu_terms($hold);
    expect($terms['cancellation']['kept_after_deadline']['amount'])->toBe(5000)->and($terms['no_show']['kept']['amount'])->toBe(5000);
    $id = fu_book($hold, ['payment_choice' => 'FULL_ONLINE', 'accepted_terms' => $terms['terms_hash']])->assertCreated()->json('data.id');
    app('auth')->forgetGuards();
    $payment = $this->postJson('/api/v1/payments', ['payable_type' => 'APPOINTMENT', 'payable_id' => $id, 'method' => 'GCASH'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.id');
    $provider = (string) DB::table('payments')->where('id', $payment)->value('provider_payment_id');
    fake_gateway()->settle($provider, PaymentStatus::Paid);
    post_webhook(...fake_gateway()->webhook($provider, 'payment.paid', 'evt_reduced'))->assertOk();
    $this->travelTo($this->newStart->subHour());
    $this->headers = session_for($this->patient);
    app('auth')->forgetGuards();

    $this->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'OTHER'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    expect((int) DB::table('refunds')->value('amount'))->toBe(60000);
});
