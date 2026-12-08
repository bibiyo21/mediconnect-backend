<?php

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Services\AppointmentStateMachine;
use App\Modules\Patients\Models\Dependent;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Increment 6.1: booking an in-person, self-pay appointment from a hold; cancel with a refund-eligibility snapshot (D-22); check-in and
 * no-show; scoped reads. The clock is pinned to a Monday-relative time so no case depends on the day the suite runs.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $this->doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $manager, $this->doctorHeaders);
    $mode = function (array $service): string {
        $id = $this->postJson('/api/v1/doctors/me/services', $service, $this->doctorHeaders)->assertCreated()->json('data.id');

        return $this->putJson("/api/v1/doctors/me/services/{$id}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    };
    $this->paidMode = $mode(in_person($this->locationId, 65000));
    $this->freeMode = $mode(in_person($this->locationId, 0, 'Free follow-up'));
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($this->paidMode, '09:00', '12:00'), $shift($this->freeMode, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $this->monday = '2027-03-08';
    $slots = fn (string $mode) => DB::table('doctor_availability_slots')->where('local_date', $this->monday)->where('doctor_service_mode_id', $mode)->orderBy('starts_at')->pluck('id')->all();
    $this->slots = $slots($this->paidMode);
    $this->freeSlots = $slots($this->freeMode);
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
});

function keyed(array $headers, ?string $key = null): array
{
    return [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()];
}

function take_hold(array $headers, string $slotId, array $extra = []): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId, ...$extra], keyed($headers))->assertCreated()->json('data.reservation_id');
}

function book(array $headers, string $reservationId, array $extra = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $reservationId, 'payer_type' => 'SELF_PAY', ...$extra], keyed($headers, $key));
}

function act(array $headers, string $id, string $action, array $body = [], ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/{$action}", $body, keyed($headers, $key));
}

function read(array $headers, string $path): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/appointments'.$path, $headers);
}

it('books a priced time as PENDING_PAYMENT at the server price, keeps the hold, and replays the same key', function () {
    $hold = take_hold($this->headers, $this->slots[0]);
    $key = (string) Str::uuid7();

    $data = book($this->headers, $hold, ['fee_amount' => 1, 'fee' => ['amount' => 1], 'status' => 'CONFIRMED'], $key)->assertCreated()->json('data');

    expect($data['status'])->toBe('PENDING_PAYMENT')
        ->and($data['fee'])->toBe(['amount' => 65000, 'currency' => 'PHP'])
        ->and($data['hold_expires_at'])->not->toBeNull()
        ->and($data['location']['id'])->toBe($this->locationId)
        ->and($data['reference_code'])->toMatch('/^MC[2-9A-HJKMNP-Z]{8}$/')
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->first(['status', 'appointment_id']))->toEqual((object) ['status' => 'ACTIVE', 'appointment_id' => $data['id']])
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $data['id'])->pluck('to_status')->all())->toBe(['PENDING_PAYMENT'])
        ->and(DB::table('appointment_participants')->where('appointment_id', $data['id'])->pluck('participant_role')->sort()->values()->all())->toBe(['DOCTOR', 'PATIENT'])
        ->and(DB::table('notifications')->where('type', 'appointments.booking_created')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'appointments.booked')->where('subject_id', $data['id'])->exists())->toBeTrue();
    expect(json_decode((string) DB::table('appointments')->value('policy_snapshot'), true))->toEqual(['free_cancellation_hours' => 24, 'late_grace_minutes' => 15, 'noshow_refund_percent' => 0, 'doctor_cancel_refund_percent' => 100]);

    expect(book($this->headers, $hold, ['fee_amount' => 1, 'fee' => ['amount' => 1], 'status' => 'CONFIRMED'], $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->json('data.id'))->toBe($data['id']);
    book($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointments')->count())->toBe(1);
});

it('confirms a free time at once and converts the hold', function () {
    $hold = take_hold($this->headers, $this->freeSlots[0]);

    book($this->headers, $hold)->assertCreated()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.hold_expires_at', null);
    expect(DB::table('appointment_slot_reservations')->value('status'))->toBe('CONVERTED');
});

it('refuses a missing key, another payer type, an expired hold and a slot the clinic changed', function () {
    $hold = take_hold($this->headers, $this->slots[0]);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], $this->headers)->assertStatus(400);
    book($this->headers, $hold, ['payer_type' => 'HMO'])->assertStatus(422);

    DB::table('doctor_schedule_exceptions')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'exception_type' => 'SICK_LEAVE', 'effect' => 'BLOCK', 'priority' => 2,
        'starts_at' => $this->monday.' 00:00:00+08', 'ends_at' => $this->monday.' 23:59:00+08', 'requested_by' => $this->doctor->user_id, 'status' => 'ACTIVE']);
    book($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    DB::table('doctor_schedule_exceptions')->delete();

    $this->travel(11)->minutes();
    book($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointments')->count())->toBe(0);
});

it('does not let anyone else use a hold, and refuses roles without the permission', function () {
    $hold = take_hold($this->headers, $this->slots[0]);

    book(session_for(patient_account()), $hold)->assertNotFound();
    app('auth')->forgetGuards();
    book(bearer(enroll_mfa(account(Role::FinanceOfficer))[2]), $hold)->assertForbidden();
    expect(DB::table('appointments')->count())->toBe(0);
});

it('books for an authorized dependant, and stops a revoked guardian', function () {
    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    $first = book($this->headers, take_hold($this->headers, $this->slots[0], ['patient_profile_id' => $childId]))->assertCreated()->json('data');
    $second = take_hold($this->headers, $this->slots[2], ['patient_profile_id' => $childId]);

    expect($first['patient']['id'])->toBe($childId)
        ->and(DB::table('appointment_participants')->where('appointment_id', $first['id'])->pluck('participant_role')->sort()->values()->all())->toBe(['DOCTOR', 'GUARDIAN']);
    expect(read($this->headers, '')->assertOk()->json('data.*.id'))->toBe([$first['id']]);

    Dependent::query()->where('dependent_patient_profile_id', $childId)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);

    book($this->headers, $second)->assertNotFound();
    read($this->headers, "/{$first['id']}")->assertNotFound();
    act($this->headers, $first['id'], 'cancel', ['reason' => 'OTHER'])->assertNotFound();
    expect(read($this->headers, '')->json('data'))->toBe([]);
});

it('expires an unpaid booking with its hold and frees the time', function () {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $this->travel(11)->minutes();

    expect(app(SlotHolds::class)->expireDue())->toBe(1)
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('EXPIRED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('OPEN')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->orderByDesc('id')->first(['to_status', 'actor_type', 'actor_id']))->toEqual((object) ['to_status' => 'EXPIRED', 'actor_type' => 'SYSTEM', 'actor_id' => null]);
});

it('lets another patient take the time of an expired booking before the expiry job runs', function () {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $this->travel(11)->minutes();
    $other = session_for(patient_account());

    book($other, take_hold($other, $this->slots[0]))->assertCreated();
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('EXPIRED');
    // The other patient's request found the stale booking; the platform expired it, not them.
    $row = DB::table('audit_logs')->where('action', 'appointments.status_changed')->where('subject_id', $id)->sole();
    expect([$row->actor_user_id, $row->actor_roles, $row->ip_hash, $row->user_agent])->toBe([null, null, null, null]);
});

it('does not release a hold that already carries a booking', function () {
    $hold = take_hold($this->headers, $this->slots[0]);
    book($this->headers, $hold)->assertCreated();
    app('auth')->forgetGuards();

    $this->deleteJson("/api/v1/availability/holds/{$hold}", [], $this->headers)->assertStatus(422);
    expect(DB::table('appointment_slot_reservations')->value('status'))->toBe('ACTIVE');
});

it('refuses a hold on a time another live appointment of the doctor overlaps', function () {
    book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated();
    DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->update(['status' => 'OPEN']); // a stale projection
    $other = session_for(patient_account());
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->freeSlots[0]], keyed($other))->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
});

it('records refund eligibility by who cancels and when (D-22)', function (string $who, string $reason, string $at, ?string $expected, string $party) {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    DB::table('appointment_slot_reservations')->update(['expires_at' => '2027-04-01 00:00:00+00']);
    DB::table('appointments')->update(['status' => 'CONFIRMED']); // paid (payment arrives in 6.2)
    $this->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));
    $headers = match ($who) {
        'patient' => session_for($this->patient),
        'doctor' => session_for(User::findOrFail($this->doctor->user_id)),
        'staff' => clinic_member($this->clinicId, Role::ClinicStaff)[1],
    };

    act($headers, $id, 'cancel', ['reason' => $reason])->assertOk()
        ->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', $expected)->assertJsonPath('data.cancelled_by_party', $party);
    expect(DB::table('appointment_slot_reservations')->value('status'))->toBe('RELEASED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('OPEN')
        ->and(DB::table('notifications')->where('type', 'appointments.cancelled')->count())->toBe(2);
    act($headers, $id, 'cancel', ['reason' => $reason])->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
})->with([
    'patient, exactly 24 h before' => ['patient', 'SCHEDULE_CONFLICT', '2027-03-07 09:00:00', 'FULL', 'PATIENT'],
    'patient, inside 24 h' => ['patient', 'SCHEDULE_CONFLICT', '2027-03-07 09:00:01', 'NONE', 'PATIENT'],
    'doctor, late' => ['doctor', 'DOCTOR_UNAVAILABLE', '2027-03-08 08:00:00', 'FULL', 'DOCTOR'],
    'clinic, late' => ['staff', 'CLINIC_CLOSED', '2027-03-08 08:00:00', 'FULL', 'CLINIC'],
    'clinic for the patient, late' => ['staff', 'PATIENT_REQUEST', '2027-03-08 08:00:00', 'NONE', 'CLINIC'],
]);

it('records no refund eligibility when an unpaid booking is cancelled', function (string $who, string $reason) {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $headers = $who === 'patient' ? $this->headers : session_for(User::findOrFail($this->doctor->user_id));

    act($headers, $id, 'cancel', ['reason' => $reason])->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', null);
})->with(['patient' => ['patient', 'SCHEDULE_CONFLICT'], 'doctor' => ['doctor', 'DOCTOR_UNAVAILABLE']]);

it('lets only clinic staff record a cancel as the patient\'s request, and tells the patient', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    act(session_for(User::findOrFail($this->doctor->user_id)), $id, 'cancel', ['reason' => 'PATIENT_REQUEST'])->assertStatus(422);
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED');

    act(clinic_member($this->clinicId, Role::ClinicStaff)[1], $id, 'cancel', ['reason' => 'PATIENT_REQUEST'])->assertOk();
    expect(DB::table('notifications')->where('type', 'appointments.cancelled')->where('data->body', 'like', '%recorded as your request%')->count())->toBe(1);
});

it('closes patient cancel at the start time and after check-in, leaving it to the clinic', function (bool $checkedIn) {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse($this->monday.($checkedIn ? ' 12:50' : ' 13:00'), 'Asia/Manila'));
    $staff = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    if ($checkedIn) {
        act($staff, $id, 'check-in')->assertOk();
    }
    $patient = session_for($this->patient);

    expect(read($patient, "/{$id}")->assertOk()->json('data.allowed_actions'))->toBe([]);
    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertStatus(409)->assertJsonPath('reason_code', 'patient_cancel_closed');
    act($staff, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
})->with(['at the start time' => [false], 'checked in before the start' => [true]]);

it('refuses check-in and no-show to staff of another location and to a doctor whose assignment ended', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $elsewhere = add_location($this->clinicId, clinic_member($this->clinicId, Role::ClinicManager)[1]);
    $there = clinic_member($this->clinicId, Role::ClinicStaff, $elsewhere)[0];
    $this->travelTo(CarbonImmutable::parse($this->monday.' 13:30', 'Asia/Manila'));

    foreach (['check-in', 'no-show'] as $action) {
        act(session_for($there), $id, $action)->assertNotFound();
    }
    DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => '2027-03-08']);
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    foreach (['check-in', 'no-show'] as $action) {
        act($doctor, $id, $action)->assertForbidden();
    }
    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED');
});

it('keeps the reason lists apart and records no eligibility for a free appointment', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');

    act($this->headers, $id, 'cancel', ['reason' => 'DOCTOR_UNAVAILABLE'])->assertStatus(422);
    act($this->headers, $id, 'cancel', ['reason' => 'my rash got worse'])->assertStatus(422);
    $key = (string) Str::uuid7();
    act($this->headers, $id, 'cancel', ['reason' => 'OTHER'], $key)->assertOk()->assertJsonPath('data.refund_eligibility', null);
    act($this->headers, $id, 'cancel', ['reason' => 'OTHER'], $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    expect(DB::table('appointment_status_history')->where('appointment_id', $id)->count())->toBe(2);
});

it('closes the open rescheduling task when a flagged appointment is cancelled', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    DB::table('rescheduling_tasks')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $id, 'reason' => 'SCHEDULE_CHANGE', 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);

    act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.needs_rescheduling', false);
    expect(DB::table('rescheduling_tasks')->value('status'))->toBe('RESOLVED');
});

it('pages the list in cursor pages of twenty without gaps or repeats', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $row = (array) DB::table('appointments')->where('id', $id)->first();
    $first = CarbonImmutable::parse((string) $row['starts_at']);
    foreach (range(1, 24) as $i) {
        // Pairs share a start time (CANCELLED rows may overlap), so the id tiebreak is exercised across the page edge.
        DB::table('appointments')->insert([...$row, 'id' => (string) Str::uuid7(), 'reference_code' => 'MCPAGE'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'status' => 'CANCELLED',
            'starts_at' => $first->addDays(intdiv($i + 1, 2)), 'ends_at' => $first->addDays(intdiv($i + 1, 2))->addMinutes(20)]);
    }

    $one = read($this->headers, '')->assertOk();
    $two = read($this->headers, '?cursor='.$one->json('meta.next_cursor'))->assertOk();

    expect($one->json('data'))->toHaveCount(20)->and($two->json('data'))->toHaveCount(5)->and($two->json('meta.next_cursor'))->toBeNull()
        ->and(array_unique([...$one->json('data.*.id'), ...$two->json('data.*.id')]))->toHaveCount(25);
});

it('checks a patient in on the day, by clinic or doctor only', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];

    act($staff, $id, 'check-in')->assertStatus(409)->assertJsonPath('reason_code', 'not_appointment_day');
    $this->travelTo(CarbonImmutable::parse($this->monday.' 12:50', 'Asia/Manila'));
    act(session_for($this->patient), $id, 'check-in')->assertForbidden();
    $staff = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    act($staff, $id, 'check-in')->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');
    act($staff, $id, 'check-in')->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
});

it('records a no-show only after the late grace, and frees the time', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse($this->monday.' 13:14', 'Asia/Manila'));
    $doctor = session_for(User::findOrFail($this->doctor->user_id));

    act($doctor, $id, 'no-show')->assertStatus(409)->assertJsonPath('reason_code', 'within_grace');
    $this->travel(1)->minutes();
    act($doctor, $id, 'no-show')->assertOk()->assertJsonPath('data.status', 'NO_SHOW');
    expect(DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->value('status'))->toBe('OPEN');
});

it('scopes reads and writes to the patient, the doctor and the clinic location', function () {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $elsewhere = add_location($this->clinicId, clinic_member($this->clinicId, Role::ClinicManager)[1]);
    [$otherClinic] = clinic_with_manager('Reyes Clinic');
    $here = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    $there = clinic_member($this->clinicId, Role::ClinicStaff, $elsewhere)[1];
    $foreign = clinic_member($otherClinic, Role::ClinicManager)[1];
    app('auth')->forgetGuards();
    [, $otherDoctor] = verified_doctor('7654321', 'ACTIVE');
    $stranger = session_for(patient_account());

    foreach ([$there, $foreign, $otherDoctor, $stranger] as $outsider) {
        read($outsider, "/{$id}")->assertNotFound();
        act($outsider, $id, 'cancel', ['reason' => 'OTHER'])->assertNotFound();
    }
    act($stranger, $id, 'no-show')->assertNotFound();
    expect(read($stranger, '')->assertOk()->json('data'))->toBe([])
        ->and(read($otherDoctor, '?as=doctor')->assertOk()->json('data'))->toBe([])
        ->and(read($there, "?as=clinic&clinic_id={$this->clinicId}")->assertOk()->json('data'))->toBe([]);
    read($foreign, "?as=clinic&clinic_id={$this->clinicId}")->assertForbidden();
    read($stranger, '?as=doctor')->assertForbidden();
    read(bearer(enroll_mfa(account(Role::Admin))[2]), "/{$id}")->assertNotFound();

    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    expect(read($here, "?as=clinic&clinic_id={$this->clinicId}")->assertOk()->json('data.*.id'))->toBe([$id])
        ->and(read($doctor, '?as=doctor')->assertOk()->json('data.*.id'))->toBe([$id]);
    $detail = read($here, "/{$id}")->assertOk()->json('data');
    expect($detail['allowed_actions'])->toBe(['cancel'])
        ->and($detail['history'][0])->toHaveKeys(['from_status', 'to_status', 'actor_type', 'occurred_at'])
        ->and($detail['patient'])->toHaveKeys(['id', 'first_name', 'last_name'])->not->toHaveKeys(['date_of_birth']);
});

it('allows exactly the transitions of architecture.md §8.5', function () {
    $map = [];
    foreach (AppointmentStatus::cases() as $from) {
        $map[$from->value] = array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStateMachine::targets($from));
    }

    expect($map)->toBe([
        'PENDING_PAYMENT' => ['CONFIRMED', 'EXPIRED', 'CANCELLED'], 'PENDING_CONFIRMATION' => ['CONFIRMED', 'EXPIRED', 'CANCELLED'],
        'CONFIRMED' => ['CHECKED_IN', 'IN_PROGRESS', 'CANCELLED', 'NO_SHOW'], 'CHECKED_IN' => ['IN_PROGRESS', 'NO_SHOW', 'CANCELLED'],
        'IN_PROGRESS' => ['COMPLETED', 'INTERRUPTED'], 'COMPLETED' => [], 'CANCELLED' => [], 'EXPIRED' => [], 'NO_SHOW' => [],
        'INTERRUPTED' => ['IN_PROGRESS', 'COMPLETED', 'CANCELLED'],
    ]);
});
