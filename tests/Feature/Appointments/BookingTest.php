<?php

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Jobs\ExpireRescheduleProposals;
use App\Modules\Appointments\Services\AppointmentStateMachine;
use App\Modules\Appointments\Services\RescheduleProposals;
use App\Modules\Appointments\Services\UndoneChanges;
use App\Modules\Patients\Models\Dependent;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Presence\Contracts\CheckOutAbsence;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use App\Shared\Services\Outbox;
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
        ->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.cancelled_by_party', $party)
        // The write answer shows it to the patient and doctor, never to clinic staff.
        ->assertJsonPath('data.refund_eligibility', $who === 'staff' ? null : $expected);
    expect(eligibility_of($id))->toBe($expected);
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

/**
 * A clinic member (or the appointment's doctor) who is also a patient here, and what to book for: their own profile or a dependant's.
 *
 * @return array{User, array<string, string>, array<string, string>} the account, its headers, the booking's extra fields
 */
function provider_as_patient(string $who): array
{
    $member = $who === 'the doctor\'s dependant' ? User::findOrFail(test()->doctor->user_id) : clinic_member(test()->clinicId, Role::ClinicStaff)[0];
    app(RoleAssignment::class)->assignApproved($member, Role::Patient);
    $member->profile()->firstOrCreate([], ['first_name' => 'Ben', 'last_name' => 'Reyes', 'date_of_birth' => '1990-05-01']);
    if (! PatientProfile::query()->where('user_id', $member->id)->exists()) {
        PatientProfile::factory()->create(['user_id' => $member->id, 'first_name' => 'Ben', 'last_name' => 'Reyes', 'date_of_birth' => '1990-05-01']);
    }
    $member = $member->refresh();
    $headers = session_for($member);
    $for = [];
    if ($who !== 'their own visit') {
        app('auth')->forgetGuards();
        test()->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Ana', 'last_name' => 'Reyes', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
            'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($headers))->assertCreated();
        $for = ['patient_profile_id' => (string) DB::table('dependents')->value('dependent_patient_profile_id')];
    }

    return [$member, $headers, $for];
}

it('lets nobody record their own visit or that of someone they act for (review book11 F-3)', function (string $who) {
    [$member, $headers, $for] = provider_as_patient($who);
    $id = book($headers, take_hold($headers, $this->freeSlots[0], $for))->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse($this->monday.' 13:20', 'Asia/Manila'));
    $headers = session_for($member);

    act($headers, $id, 'check-in')->assertForbidden();
    act($headers, $id, 'no-show')->assertForbidden();
    expect(read($headers, "/{$id}")->assertOk()->json('data.allowed_actions'))->not->toContain('check_in')->not->toContain('no_show');
    $colleague = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    act($colleague, $id, 'check-in')->assertOk();
    act($headers, $id, 'complete')->assertForbidden();
    expect(read($headers, "/{$id}")->assertOk()->json('data.allowed_actions'))->not->toContain('complete')
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CHECKED_IN');
    act($colleague, $id, 'complete')->assertOk()->assertJsonPath('data.status', 'COMPLETED');
})->with(['their own visit', 'their dependant', 'the doctor\'s dependant']);

it('lets nobody cancel as the clinic, or propose a new time for, their own visit or that of someone they act for', function (string $who) {
    [$member, $headers, $for] = provider_as_patient($who);
    $id = book($headers, take_hold($headers, $this->slots[0], $for))->assertCreated()->json('data.id');
    DB::table('appointment_slot_reservations')->where('appointment_id', $id)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
    $headers = session_for($member);

    // A clinic's reason would return the whole fee whatever the notice.
    foreach (['CLINIC_CLOSED', 'DOCTOR_UNAVAILABLE', ...($who === 'the doctor\'s dependant' ? [] : ['PATIENT_REQUEST'])] as $reason) {
        act($headers, $id, 'cancel', ['reason' => $reason])->assertForbidden();
    }
    propose($headers, $id, $this->slots[2])->assertForbidden();
    expect(read($headers, "/{$id}")->assertOk()->json('data.allowed_actions'))->toContain('cancel', 'reschedule')->not->toContain('propose_reschedule')
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('appointment_reschedule_proposals')->count())->toBe(0);
    // Another clinic member's time is not taken from them either: a colleague proposes and they cannot withdraw it.
    $colleague = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    $proposalId = propose($colleague, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');
    answer($headers, $id, $proposalId, 'withdraw')->assertForbidden();
    answer($headers, $id, $proposalId, 'decline')->assertOk();
    // As the patient they keep every patient action, under the patient's rules.
    act($headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.cancelled_by_party', 'PATIENT');
})->with(['their own visit', 'their dependant', 'the doctor\'s dependant']);

it('takes no desk action from whoever made the booking, also after they removed the child (review book12 B-2)', function () {
    [$member, $headers, $for] = provider_as_patient('their dependant');
    $id = book($headers, take_hold($headers, $this->slots[0], $for))->assertCreated()->json('data.id');
    DB::table('appointment_slot_reservations')->where('appointment_id', $id)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
    $headers = session_for($member);
    app('auth')->forgetGuards();
    $this->deleteJson("/api/v1/patients/me/dependents/{$for['patient_profile_id']}", [], $headers)->assertOk();
    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:20', 'Asia/Manila'));
    $headers = session_for($member);

    foreach (['CLINIC_CLOSED', 'DOCTOR_UNAVAILABLE', 'PATIENT_REQUEST'] as $reason) {
        act($headers, $id, 'cancel', ['reason' => $reason])->assertForbidden();
    }
    propose($headers, $id, $this->slots[4])->assertForbidden();
    act($headers, $id, 'check-in')->assertForbidden();
    act($headers, $id, 'no-show')->assertForbidden();
    expect(read($headers, "/{$id}")->assertOk()->json('data.allowed_actions'))->toBe([])
        ->and(DB::table('refunds')->count())->toBe(0)->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED');
    $colleague = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    act($colleague, $id, 'check-in')->assertOk();
    act($headers, $id, 'complete')->assertForbidden();
    act($colleague, $id, 'complete')->assertOk();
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
        ->and($detail['patient'])->toHaveKeys(['id', 'first_name', 'last_name'])->not->toHaveKey('date_of_birth');
});

it('allows exactly the transitions of architecture.md §8.5', function () {
    $map = [];
    foreach (AppointmentStatus::cases() as $from) {
        $map[$from->value] = array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStateMachine::targets($from));
    }

    expect($map)->toBe([
        'PENDING_PAYMENT' => ['CONFIRMED', 'PENDING_CONFIRMATION', 'EXPIRED', 'CANCELLED'], 'PENDING_CONFIRMATION' => ['CONFIRMED', 'EXPIRED', 'CANCELLED'],
        'CONFIRMED' => ['CHECKED_IN', 'IN_PROGRESS', 'CANCELLED', 'NO_SHOW'], 'CHECKED_IN' => ['IN_PROGRESS', 'COMPLETED', 'NO_SHOW', 'CANCELLED'],
        'IN_PROGRESS' => ['COMPLETED', 'INTERRUPTED'], 'COMPLETED' => [], 'CANCELLED' => [], 'EXPIRED' => [], 'NO_SHOW' => [],
        'INTERRUPTED' => ['IN_PROGRESS', 'COMPLETED', 'CANCELLED'],
    ]);
});

/*
 * Increment 6.3: reschedule onto a new hold. No money moves; anything that would is refused with a reason code.
 */

function move_to(array $headers, string $appointmentId, string $reservationId, ?string $key = null): TestResponse
{
    return act($headers, $appointmentId, 'reschedule', ['reservation_id' => $reservationId], $key);
}

/** A priced booking as it looks once paid (the payment itself is covered by the payment tests). */
function paid_booking(array $headers, string $slotId): string
{
    $id = book($headers, take_hold($headers, $slotId))->assertCreated()->json('data.id');
    DB::table('appointment_slot_reservations')->where('appointment_id', $id)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);

    return $id;
}

function eligibility_of(string $appointmentId): ?string
{
    return DB::table('appointments')->where('id', $appointmentId)->value('refund_eligibility');
}

function slot_status(string $slotId): string
{
    return (string) DB::table('doctor_availability_slots')->where('id', $slotId)->value('status');
}

it('moves a paid appointment to a new time on the same row, closes its rescheduling task and replays the key', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    DB::table('rescheduling_tasks')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $id, 'reason' => 'SCHEDULE_CHANGE', 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
    $before = DB::table('appointments')->where('id', $id)->first();
    $hold = take_hold($this->headers, $this->slots[2]);
    expect(read($this->headers, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel', 'reschedule']);
    $key = (string) Str::uuid7();

    $data = move_to($this->headers, $id, $hold, $key)->assertOk()->json('data');

    $after = DB::table('appointments')->where('id', $id)->first();
    expect($data['id'])->toBe($id)->and($data['status'])->toBe('CONFIRMED')->and($data['needs_rescheduling'])->toBeFalse()->and($data['fee']['amount'])->toBe(65000)
        ->and([$after->reference_code, $after->policy_snapshot, $after->reschedule_count])->toBe([$before->reference_code, $before->policy_snapshot, 1])
        ->and($after->rescheduled_from_starts_at)->toBe($before->starts_at)
        ->and($after->doctor_availability_slot_id)->toBe($this->slots[2])
        ->and($after->starts_at)->not->toBe($before->starts_at)
        ->and([slot_status($this->slots[0]), slot_status($this->slots[2])])->toBe(['OPEN', 'BOOKED'])
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->first(['status', 'appointment_id']))->toEqual((object) ['status' => 'CONVERTED', 'appointment_id' => $id])
        ->and(DB::table('rescheduling_tasks')->first(['status', 'resolution']))->toEqual((object) ['status' => 'RESOLVED', 'resolution' => 'APPOINTMENT_RESCHEDULED'])
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('reason', 'RESCHEDULED')->sole())
        ->old_starts_at->toBe($before->starts_at)->new_starts_at->toBe($after->starts_at)->actor_type->toBe('PATIENT')
        ->and(DB::table('audit_logs')->where('action', 'appointments.rescheduled')->where('subject_id', $id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'appointments.rescheduled')->count())->toBe(2)
        ->and(DB::table('payments')->count() + DB::table('refunds')->count())->toBe(0)
        ->and(read($this->headers, "/{$id}")->json('data.history.*.reason'))->toBe([null, 'RESCHEDULED'])
        ->and(read($this->headers, "/{$id}")->json('data.doctor_service_mode_id'))->toBe(DB::table('appointments')->where('id', $id)->value('doctor_service_mode_id'));

    move_to($this->headers, $id, $hold, $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
    move_to($this->headers, $id, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1);
});

it('moves a free appointment even close to its start', function () {
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    $this->travelTo(CarbonImmutable::parse($this->monday.' 11:00', 'Asia/Manila'));
    $patient = session_for($this->patient);

    move_to($patient, $id, take_hold($patient, $this->freeSlots[3]))->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    expect(slot_status($this->freeSlots[0]))->toBe('OPEN');
});

it('closes a paid reschedule with the free cancellation window unless the provider flagged it, and always at the start', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $this->travelTo(CarbonImmutable::parse('2027-03-07 09:00:01', 'Asia/Manila'));
    $patient = session_for($this->patient);
    $next = DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')->where('doctor_service_mode_id', $this->paidMode)->orderBy('starts_at')->value('id');
    $hold = take_hold($patient, $next);

    move_to($patient, $id, $hold)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'reschedule_window_closed');
    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel'])
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('ACTIVE');

    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel', 'reschedule']);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila'));
    $patient = session_for($this->patient);
    move_to($patient, $id, take_hold($patient, $next))->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_started');
});

// Starts Monday 2027-03-08 09:00 Manila with 24 free hours: the window closes at Sunday 09:00:00 inclusive.
it('judges a move and a patient cancel by the window, and by the provider flag after it (D-22a)', function (string $at, bool $flagged, bool $movable, string $refund) {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => $flagged]);
    $this->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));
    $patient = session_for($this->patient);

    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe($movable ? ['cancel', 'reschedule'] : ['cancel']);
    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', $refund)->assertJsonPath('data.needs_rescheduling', false);
})->with([
    'exactly 24 h before' => ['2027-03-07 09:00:00', false, true, 'FULL'],
    'exactly 24 h before, flagged' => ['2027-03-07 09:00:00', true, true, 'FULL'],
    '1 s after the window closed' => ['2027-03-07 09:00:01', false, false, 'NONE'],
    '1 s after the window closed, flagged' => ['2027-03-07 09:00:01', true, true, 'FULL'],
    '1 s before the start, flagged' => ['2027-03-08 08:59:59', true, true, 'FULL'],
]);

it('gives a moved flagged appointment the normal rules at its new time', function (string $at, string $refund) {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    $this->travelTo(CarbonImmutable::parse('2027-03-07 09:00:01', 'Asia/Manila'));
    $patient = session_for($this->patient);
    $next = DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')->where('doctor_service_mode_id', $this->paidMode)->orderBy('starts_at')->value('id');

    move_to($patient, $id, take_hold($patient, $next))->assertOk()->assertJsonPath('data.needs_rescheduling', false);
    $this->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));
    $patient = session_for($this->patient);

    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', $refund);
    expect(DB::table('refunds')->count())->toBe(0);
})->with([
    'cancelled in time' => ['2027-03-07 10:00:00', 'FULL'],
    'cancelled too late' => ['2027-03-15 08:00:00', 'NONE'],
]);

it('gives the flagged refund right to a cancel staff record for the patient, but not after the start', function () {
    $recorded = paid_booking($this->headers, $this->slots[0]);
    $late = paid_booking($this->headers, $this->slots[2]);
    DB::table('appointments')->whereIn('id', [$recorded, $late])->update(['needs_rescheduling' => true]);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 08:00', 'Asia/Manila'));
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[0];
    act(session_for($staff), $recorded, 'cancel', ['reason' => 'PATIENT_REQUEST'])->assertOk();
    expect(eligibility_of($recorded))->toBe('FULL');

    $this->travelTo(CarbonImmutable::parse($this->monday.' 11:00', 'Asia/Manila'));
    act(session_for($this->patient), $late, 'cancel', ['reason' => 'OTHER'])->assertStatus(409)->assertJsonPath('reason_code', 'patient_cancel_closed');
    act(session_for($staff), $late, 'cancel', ['reason' => 'PATIENT_REQUEST'])->assertOk();
    expect(eligibility_of($late))->toBe('NONE');
});

it('keeps a booking movable after the doctor edits the service, unless the fee changed', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $edit = function (array $changes): void {
        app('auth')->forgetGuards();
        $service = DB::table('doctor_service_modes')->where('id', $this->paidMode)->value('doctor_service_id');
        $this->patchJson("/api/v1/doctors/me/services/{$service}", $changes, $this->doctorHeaders)->assertOk();
        expect(DB::table('doctor_service_modes')->where('id', $this->paidMode)->value('doctor_service_id'))->not->toBe($service);
    };

    $edit(['name' => 'General consultation']);
    move_to($this->headers, $id, take_hold($this->headers, $this->slots[2]))->assertOk();

    $edit(['fee_amount' => 70000]);
    move_to($this->headers, $id, take_hold($this->headers, $this->slots[3]))->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_price_differs');
    expect(DB::table('appointments')->where('id', $id)->first(['doctor_availability_slot_id', 'fee_amount', 'reschedule_count']))
        ->toEqual((object) ['doctor_availability_slot_id' => $this->slots[2], 'fee_amount' => 65000, 'reschedule_count' => 1]);
});

it('lets an authorized guardian move a dependant\'s appointment, and stops a revoked one', function () {
    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0], ['patient_profile_id' => $childId]))->assertCreated()->json('data.id');

    move_to($this->headers, $id, take_hold($this->headers, $this->freeSlots[2], ['patient_profile_id' => $childId]))->assertOk();
    $hold = take_hold($this->headers, $this->freeSlots[3], ['patient_profile_id' => $childId]);
    Dependent::query()->where('dependent_patient_profile_id', $childId)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);

    move_to($this->headers, $id, $hold)->assertNotFound();
    expect(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1);
});

it('refuses another service, another patient\'s hold and an unconfirmed booking, leaving the old time', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $old = DB::table('appointments')->where('id', $id)->value('starts_at');

    move_to($this->headers, $id, $other = take_hold($this->headers, $this->freeSlots[0]))->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_other_service');
    app('auth')->forgetGuards();
    $this->deleteJson("/api/v1/availability/holds/{$other}", [], $this->headers)->assertSuccessful();

    $hold = take_hold($this->headers, $this->slots[2]);

    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    move_to($this->headers, $id, take_hold($this->headers, $this->slots[3], ['patient_profile_id' => $childId]))->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_other_patient');

    expect(DB::table('appointments')->where('id', $id)->first(['starts_at', 'reschedule_count']))->toEqual((object) ['starts_at' => $old, 'reschedule_count' => 0])
        ->and(slot_status($this->slots[0]))->toBe('BOOKED');

    $unpaid = book($this->headers, $hold)->assertCreated()->json('data.id');
    move_to($this->headers, $unpaid, $hold)->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_not_confirmed');
});

it('keeps the appointment when the new hold has expired', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $hold = take_hold($this->headers, $this->slots[2]);
    $this->travel(11)->minutes();

    move_to(session_for($this->patient), $id, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(slot_status($this->slots[0]))->toBe('BOOKED')->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(0);
});

it('lets only the patient or guardian reschedule', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $hold = take_hold($this->headers, $this->slots[2]);
    $stranger = session_for(patient_account());
    [$otherClinic] = clinic_with_manager('Reyes Clinic');
    $foreign = clinic_member($otherClinic, Role::ClinicManager)[1];

    // No standing at all: the appointment is not revealed, with their own hold or someone else's.
    move_to($stranger, $id, take_hold($stranger, $this->slots[3]))->assertNotFound();
    move_to($stranger, $id, $hold)->assertNotFound();
    move_to($foreign, $id, $hold)->assertNotFound();
    move_to(bearer(enroll_mfa(account(Role::FinanceOfficer))[2]), $id, $hold)->assertForbidden();
    // The doctor and the clinic have the permission, but moving someone's booking is not offered to them yet.
    foreach ([session_for(User::findOrFail($this->doctor->user_id)), clinic_member($this->clinicId, Role::ClinicStaff)[1]] as $provider) {
        move_to($provider, $id, $hold)->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_patient_only');
        expect(read($provider, "/{$id}")->json('data.allowed_actions'))->not->toContain('reschedule');
    }
    // A hold of somebody else is not usable by the patient either.
    $theirs = take_hold($stranger, $this->freeSlots[0]);
    move_to($this->headers, $id, $theirs)->assertNotFound();
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$id}/reschedule", ['reservation_id' => $hold], $this->headers)->assertStatus(400);
    move_to($this->headers, $id, 'not-a-uuid')->assertStatus(422);
    expect(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(0);
});

/*
 * D-22b: a doctor or clinic proposes a new time; only the patient or guardian can move the booking onto it.
 */

function propose(array $headers, string $appointmentId, string $slotId, ?string $key = null): TestResponse
{
    return act($headers, $appointmentId, 'reschedule-proposals', ['slot_id' => $slotId], $key);
}

function answer(array $headers, string $appointmentId, string $proposalId, string $answer): TestResponse
{
    return act($headers, $appointmentId, "reschedule-proposals/{$proposalId}/{$answer}");
}

function starts_of(string $appointmentId): string
{
    return (string) DB::table('appointments')->where('id', $appointmentId)->value('starts_at');
}

it('moves nothing on a proposal, and moves on the patient\'s acceptance', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $old = starts_of($id);
    expect(read($staff, "/{$id}")->json('data.allowed_actions'))->toContain('propose_reschedule')->not->toContain('reschedule');

    $key = (string) Str::uuid7();
    $data = propose($staff, $id, $this->slots[2], $key)->assertCreated()->assertJsonPath('data.reschedule_proposal.proposed_by', 'CLINIC')->json('data');
    $proposal = $data['reschedule_proposal'];
    propose($staff, $id, $this->slots[2], $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

    expect(starts_of($id))->toBe($old)
        ->and($data['allowed_actions'])->toContain('withdraw_reschedule')->not->toContain('propose_reschedule')
        ->and($data['hold_expires_at'])->toBeNull()
        ->and($proposal['expires_at'])->toBe(CarbonImmutable::now()->addDay()->utc()->toIso8601ZuluString())
        ->and($proposal['free_cancel_until_if_accepted'])->toBe(CarbonImmutable::parse($proposal['starts_at'])->subDay()->toIso8601ZuluString())
        ->and(slot_status($this->slots[2]))->toBe('HELD')
        ->and(DB::table('appointment_reschedule_proposals')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'appointments.reschedule_proposed')->pluck('notifiable_id')->all())->toBe([$this->patient->id])
        ->and(DB::table('audit_logs')->where('action', 'appointments.reschedule_proposed')->where('subject_id', $id)->exists())->toBeTrue();
    // The proposed time does not use up the patient's own two holds.
    take_hold($this->headers, $this->freeSlots[0]);
    take_hold($this->headers, $this->freeSlots[1]);
    expect(read($this->headers, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel', 'reschedule', 'accept_reschedule', 'decline_reschedule']);

    $moved = answer($this->headers, $id, $proposal['id'], 'accept')->assertOk()->assertJsonPath('data.starts_at', $proposal['starts_at'])
        ->assertJsonPath('data.reschedule_proposal', null)->json('data');

    expect($moved['status'])->toBe('CONFIRMED')
        ->and(slot_status($this->slots[0]))->toBe('OPEN')->and(slot_status($this->slots[2]))->toBe('BOOKED')
        ->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1)
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('ACCEPTED')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('reason', 'RESCHEDULED')->value('actor_type'))->toBe('PATIENT')
        ->and(DB::table('notifications')->where('type', 'appointments.rescheduled')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'appointments.reschedule_proposal_accepted')->exists())->toBeTrue();
    answer($this->headers, $id, $proposal['id'], 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_closed');
});

it('keeps proposing with the provider and answering with the patient', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    $proposalId = propose($doctor, $id, $this->slots[2])->assertCreated()->assertJsonPath('data.reschedule_proposal.proposed_by', 'DOCTOR')->json('data.reschedule_proposal.id');
    $reservation = (string) DB::table('appointment_reschedule_proposals')->value('reservation_id');
    $old = starts_of($id);

    foreach (['accept', 'decline'] as $answer) {
        answer($doctor, $id, $proposalId, $answer)->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_patient_only');
    }
    // The held time cannot be turned into a booking, a move or a release by the one who holds it.
    book($doctor, $reservation)->assertNotFound();
    app('auth')->forgetGuards();
    $this->deleteJson("/api/v1/availability/holds/{$reservation}", [], $doctor)->assertStatus(422);
    propose($this->headers, $id, $this->slots[3])->assertStatus(409)->assertJsonPath('reason_code', 'proposal_provider_only');
    answer($this->headers, $id, $proposalId, 'withdraw')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_provider_only');
    expect(starts_of($id))->toBe($old)->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('PENDING');
});

it('scopes proposals to the appointment\'s doctor and clinic location', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    app('auth')->forgetGuards();
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    $elsewhere = clinic_member($this->clinicId, Role::ClinicStaff, add_location($this->clinicId, $manager))[1];
    [$otherClinic] = clinic_with_manager('Reyes Clinic');
    $foreign = clinic_member($otherClinic, Role::ClinicManager)[1];
    $otherDoctor = session_for(User::findOrFail(verified_doctor('7654321', 'ACTIVE')[0]->user_id));
    $strangers = [$elsewhere, $foreign, $otherDoctor, session_for(patient_account())];

    foreach ($strangers as $who) {
        propose($who, $id, $this->slots[2])->assertNotFound();
    }
    $finance = bearer(enroll_mfa(account(Role::FinanceOfficer))[2]);
    propose($finance, $id, $this->slots[2])->assertForbidden();
    expect(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(0);

    $proposalId = propose($manager, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');
    foreach ($strangers as $who) {
        foreach (['accept', 'decline', 'withdraw'] as $answer) {
            answer($who, $id, $proposalId, $answer)->assertNotFound();
        }
    }
    // A proposal belongs to its own appointment only.
    $other = paid_booking(session_for($second = patient_account()), $this->slots[4]);
    answer(session_for($second), $other, $proposalId, 'accept')->assertNotFound();
    // A doctor who no longer works there cannot offer times there.
    answer($manager, $id, $proposalId, 'withdraw')->assertOk();
    DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => now()]);
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    propose($doctor, $id, $this->slots[3])->assertForbidden();
    expect(read($doctor, "/{$id}")->json('data.allowed_actions'))->not->toContain('propose_reschedule');
});

it('lets a guardian answer for a dependant, never the same person as both sides', function () {
    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    $id = book($this->headers, take_hold($this->headers, $this->freeSlots[0], ['patient_profile_id' => $childId]))->assertCreated()->json('data.id');
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];

    $first = propose($staff, $id, $this->freeSlots[2])->assertCreated()->assertJsonPath('data.reschedule_proposal.free_cancel_until_if_accepted', null)->json('data.reschedule_proposal.id');
    answer($this->headers, $id, $first, 'accept')->assertOk();

    $second = propose($staff, $id, $this->freeSlots[3])->assertCreated()->json('data.reschedule_proposal.id');
    Dependent::query()->where('dependent_patient_profile_id', $childId)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);
    answer($this->headers, $id, $second, 'accept')->assertNotFound();

    // A clinic member booked at their own clinic moves it as the patient, under the patient's rules.
    [$member, $memberHeaders] = clinic_member($this->clinicId, Role::ClinicStaff);
    DB::table('model_has_roles')->insert(['role_id' => DB::table('roles')->where('name', 'PATIENT')->value('id'), 'model_type' => (new User)->getMorphClass(), 'model_id' => $member->id]);
    DB::table('patient_profiles')->where('id', DB::table('appointments')->where('id', $id)->value('patient_profile_id'))->update(['user_id' => $member->id]);
    propose($memberHeaders, $id, $this->freeSlots[4])->assertForbidden(); // their own visit: not as the clinic (god, 2026-12-25)
});

it('allows one open proposal, for the same service and fee, on a confirmed appointment before its start', function () {
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $unpaid = book($this->headers, take_hold($this->headers, $this->slots[1]))->assertCreated()->json('data.id');
    propose($staff, $unpaid, $this->slots[5])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_not_confirmed');
    $id = paid_booking($this->headers, $this->slots[0]);

    propose($staff, $id, $this->freeSlots[0])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_other_service');
    propose($staff, $id, $this->slots[1])->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    propose($staff, $id, (string) Str::uuid7())->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointment_reschedule_proposals')->count())->toBe(0)->and(slot_status($this->freeSlots[0]))->toBe('OPEN');

    propose($staff, $id, $this->slots[2])->assertCreated();
    propose($staff, $id, $this->slots[3])->assertStatus(409)->assertJsonPath('reason_code', 'proposal_open');
    expect(slot_status($this->slots[3]))->toBe('OPEN');

    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila'));
    propose(clinic_member($this->clinicId, Role::ClinicStaff)[1], $id, $this->slots[3])->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_started');
});

it('changes nothing when a proposal is declined or withdrawn, and frees the time', function (string $answer, string $status) {
    $id = paid_booking($this->headers, $this->slots[0]);
    [$staffUser, $staff] = clinic_member($this->clinicId, Role::ClinicStaff);
    $before = DB::table('appointments')->where('id', $id)->first();
    $proposalId = propose($staff, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');

    answer($answer === 'decline' ? $this->headers : $staff, $id, $proposalId, $answer)->assertOk()->assertJsonPath('data.reschedule_proposal', null);

    expect(DB::table('appointments')->where('id', $id)->first())->toEqual($before)
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe($status)
        ->and(slot_status($this->slots[2]))->toBe('OPEN')->and(slot_status($this->slots[0]))->toBe('BOOKED')
        ->and(DB::table('notifications')->where('type', 'appointments.reschedule_'.strtolower($status))->pluck('notifiable_id')->all())->toBe([$answer === 'decline' ? $staffUser->id : $this->patient->id])
        ->and(DB::table('audit_logs')->where('action', 'appointments.reschedule_proposal_'.strtolower($status))->exists())->toBeTrue();
    answer($this->headers, $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_closed');
})->with([['decline', 'DECLINED'], ['withdraw', 'WITHDRAWN']]);

it('expires an unanswered proposal after 24 hours, never past the current or the new start', function () {
    $id = paid_booking($this->headers, $this->slots[2]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $proposalId = propose($staff, $id, $this->slots[4])->assertCreated()->json('data.reschedule_proposal.id');
    $old = starts_of($id);

    $this->travel(25)->hours();
    // Closed from the moment it expires, whether or not a job has run.
    answer(session_for($this->patient), $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_closed');
    read(session_for($this->patient), "/{$id}")->assertJsonPath('data.reschedule_proposal', null);
    app(SlotHolds::class)->expireDue();
    (new ExpireRescheduleProposals)->handle(app(RescheduleProposals::class));

    expect(starts_of($id))->toBe($old)
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('EXPIRED')
        ->and(slot_status($this->slots[4]))->toBe('OPEN')
        ->and(DB::table('notifications')->where('type', 'appointments.reschedule_expired')->count())->toBe(2)
        ->and(app(RescheduleProposals::class)->expireDue())->toBe(0);

    // Six hours before the visit: half way to the last moment the new time could still be booked (its start less the 60 minute notice).
    $this->travelTo(CarbonImmutable::parse($this->monday.' 03:00', 'Asia/Manila'));
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $later = propose($staff, $id, $this->slots[4])->assertCreated()->json('data.reschedule_proposal');
    $halfway = fn (array $p) => CarbonImmutable::now()->addSeconds(intdiv((int) CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse($p['starts_at'])->subHour()), 2))->utc()->toIso8601ZuluString();
    expect($later['expires_at'])->toBe($halfway($later));
    answer($staff, $id, $later['id'], 'withdraw')->assertOk();
    $earlier = propose($staff, $id, $this->slots[0])->assertCreated()->json('data.reschedule_proposal');
    expect($earlier['expires_at'])->toBe($halfway($earlier));

    // A stale proposal does not block a new one before the job has run.
    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:05', 'Asia/Manila'));
    propose(clinic_member($this->clinicId, Role::ClinicStaff)[1], $id, $this->slots[4])->assertCreated();
    expect(DB::table('appointment_reschedule_proposals')->where('status', 'EXPIRED')->count())->toBe(2);
});

it('creates and removes no refund right by proposing, and keeps the D-22a right until the patient accepts', function (bool $flagged) {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => $flagged]);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 00:00', 'Asia/Manila')); // inside the free-cancel window
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $patient = session_for($this->patient);
    $declined = propose($staff, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');
    answer($patient, $id, $declined, 'decline')->assertOk()->assertJsonPath('data.needs_rescheduling', $flagged);
    propose($staff, $id, $this->slots[2])->assertCreated();

    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', $flagged ? 'FULL' : 'NONE');
})->with([true, false]);

it('lets the patient accept inside the window, and applies the normal rules to the new time', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 00:00', 'Asia/Manila'));
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $patient = session_for($this->patient);
    $proposal = propose($staff, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal');
    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel', 'accept_reschedule', 'decline_reschedule'])
        ->and(CarbonImmutable::parse($proposal['free_cancel_until_if_accepted'])->isPast())->toBeTrue();

    answer($patient, $id, $proposal['id'], 'accept')->assertOk();

    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');
});

it('closes the proposal when the appointment is cancelled, moved or checked in', function (string $change) {
    $id = paid_booking($this->headers, $this->slots[0]);
    if ($change === 'check_in') {
        $this->travelTo(CarbonImmutable::parse($this->monday.' 08:00', 'Asia/Manila'));
    }
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $patient = session_for($this->patient);
    $proposalId = propose($staff, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');

    match ($change) {
        'cancel' => act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk(),
        'move' => move_to($patient, $id, take_hold($patient, $this->slots[4]))->assertOk(),
        'check_in' => act($staff, $id, 'check-in')->assertOk(),
    };

    expect(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('SUPERSEDED')
        ->and(slot_status($this->slots[2]))->toBe('OPEN')
        ->and(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(0);
    answer($patient, $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_closed');
})->with(['cancel', 'move', 'check_in']);

it('refuses acceptance when the proposed time or its price changed, leaving the old time', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $proposalId = propose($staff, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');
    $old = starts_of($id);

    DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->where('fee_amount', 65000)->update(['fee_amount' => 70000]);
    answer($this->headers, $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_price_differs');
    DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->where('fee_amount', 70000)->update(['fee_amount' => 65000]);
    DB::table('doctor_schedule_exceptions')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'exception_type' => 'SICK_LEAVE', 'effect' => 'BLOCK', 'priority' => 2,
        'starts_at' => $this->monday.' 00:00:00+08', 'ends_at' => $this->monday.' 23:59:00+08', 'requested_by' => $this->doctor->user_id, 'status' => 'ACTIVE']);
    answer($this->headers, $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');

    expect(starts_of($id))->toBe($old)->and(slot_status($this->slots[0]))->toBe('BOOKED')
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('PENDING');
});

function next_monday_slots(object $test): array
{
    return DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')->where('doctor_service_mode_id', $test->paidMode)->orderBy('starts_at')->pluck('id')->all();
}

/** A paid booking on Monday 09:00, accepted onto the following Monday after the free-cancel cutoff passed. */
function accepted_late(object $test): array
{
    $id = paid_booking($test->headers, $test->slots[0]);
    $cutoff = CarbonImmutable::parse(starts_of($id))->subDay();
    $test->travelTo(CarbonImmutable::parse($test->monday.' 00:00', 'Asia/Manila'));
    $staff = clinic_member($test->clinicId, Role::ClinicStaff)[1];
    $patient = session_for($test->patient);
    $proposal = propose($staff, $id, next_monday_slots($test)[0])->assertCreated()->json('data.reschedule_proposal');
    expect($proposal['free_cancel_until_if_accepted'])->toBe($cutoff->utc()->toIso8601ZuluString());
    answer($patient, $id, $proposal['id'], 'accept')->assertOk();

    return [$id, $patient, $staff, $cutoff];
}

it('does not reopen a passed free-cancel cutoff through an acceptance, also after further moves', function (string $recordedBy) {
    [$id, $patient, $staff, $cutoff] = accepted_late($this);

    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel']);
    move_to($patient, $id, take_hold($patient, next_monday_slots($this)[2]))->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_window_closed');
    $again = propose($staff, $id, next_monday_slots($this)[4])->assertCreated()->json('data.reschedule_proposal');
    expect($again['free_cancel_until_if_accepted'])->toBe($cutoff->utc()->toIso8601ZuluString());
    answer($patient, $id, $again['id'], 'accept')->assertOk();

    act($recordedBy === 'patient' ? $patient : $staff, $id, 'cancel', ['reason' => $recordedBy === 'patient' ? 'OTHER' : 'PATIENT_REQUEST'])
        ->assertOk();
    expect(eligibility_of($id))->toBe('NONE');
})->with(['patient', 'staff for the patient']);

it('keeps the provider cancel and the needs_rescheduling rights after a late acceptance', function () {
    [$id, $patient, $staff, $cutoff] = accepted_late($this);
    $other = DB::table('appointments')->where('id', $id)->value('free_cancel_until');
    expect(CarbonImmutable::parse((string) $other)->equalTo($cutoff))->toBeTrue();

    // Flagged again: move or cancel in full; the D-22a move does not reopen the old cutoff either.
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel', 'reschedule']);
    move_to($patient, $id, take_hold($patient, next_monday_slots($this)[2]))->assertOk();
    expect(read($patient, "/{$id}")->json('data.allowed_actions'))->toBe(['cancel']);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');

    $second = paid_booking($patient, $this->slots[2]);
    DB::table('appointments')->where('id', $second)->update(['free_cancel_until' => $cutoff]);
    act($staff, $second, 'cancel', ['reason' => 'DOCTOR_UNAVAILABLE'])->assertOk();
    expect(eligibility_of($second))->toBe('FULL');
});

it('keeps the normal rules when the acceptance is before the cutoff, or the booking is flagged', function (bool $flagged) {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => $flagged]);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 00:00', 'Asia/Manila')->subDays($flagged ? 0 : 2));
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    $patient = session_for($this->patient);
    $proposal = propose($staff, $id, next_monday_slots($this)[0])->assertCreated()->json('data.reschedule_proposal');
    expect($proposal['free_cancel_until_if_accepted'])->toBe(CarbonImmutable::parse($proposal['starts_at'])->subDay()->toIso8601ZuluString());
    answer($patient, $id, $proposal['id'], 'accept')->assertOk();

    expect(DB::table('appointments')->where('id', $id)->value('free_cancel_until'))->toBeNull();
    act($patient, $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
})->with([true, false]);

it('reopens an unanswered same-day time while it can still be booked', function () {
    $id = paid_booking($this->headers, next_monday_slots($this)[0]);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 07:00', 'Asia/Manila'));
    $staff = clinic_member($this->clinicId, Role::ClinicStaff)[1];
    // 11:30 today, 60 minute notice: bookable until 10:30, so held from 07:00 until 08:45.
    $proposal = propose($staff, $id, $this->slots[6])->assertCreated()->json('data.reschedule_proposal');
    expect($proposal['expires_at'])->toBe(CarbonImmutable::parse($this->monday.' 08:45', 'Asia/Manila')->utc()->toIso8601ZuluString());

    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila'));
    take_hold(session_for(patient_account()), $this->slots[6]);
});

it('refuses acceptance once the proposer lost standing, and gives the time back', function (string $lost) {
    $id = paid_booking($this->headers, $this->slots[0]);
    [$staffUser, $staff] = clinic_member($this->clinicId, Role::ClinicStaff);
    $proposer = $lost === 'assignment' ? session_for(User::findOrFail($this->doctor->user_id)) : $staff;
    $proposalId = propose($proposer, $id, $this->slots[2])->assertCreated()->json('data.reschedule_proposal.id');
    $old = starts_of($id);

    match ($lost) {
        'membership' => DB::table('clinic_members')->where('user_id', $staffUser->id)->delete(),
        'account' => DB::table('users')->where('id', $staffUser->id)->update(['status' => 'SUSPENDED']),
        'assignment' => DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $this->doctor->id)->update(['status' => 'ENDED', 'effective_until' => now()]),
    };
    app('auth')->forgetGuards();
    expect(read($this->headers, "/{$id}")->json('data.allowed_actions'))->toContain('decline_reschedule')->not->toContain('accept_reschedule');
    answer($this->headers, $id, $proposalId, 'accept')->assertStatus(409)->assertJsonPath('reason_code', 'proposal_closed');

    expect(starts_of($id))->toBe($old)
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe('SUPERSEDED')
        ->and(slot_status($this->slots[2]))->toBe('OPEN')
        ->and(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(0);
})->with(['membership', 'account', 'assignment']);

/*
 * D-22a, owner 2026-12-09: undoing the change that flagged an appointment clears the flag. Real provider actions, no direct flag writes.
 */

/** A paid CONFIRMED booking on Monday 09:00, with the clock moved past its free-cancel window. */
function late_booking(object $test, string $at = '2027-03-08 08:00'): string
{
    $id = paid_booking($test->headers, $test->slots[0]);
    $test->travelTo(CarbonImmutable::parse($at, 'Asia/Manila'));

    return $id;
}

/** One doctor sign-in per test: a new one for every action trips the login limit. */
function doctor_now(object $test): array
{
    return $test->doctorNow ??= session_for(User::findOrFail($test->doctor->user_id));
}

function block_monday(object $test, string $type = 'SICK_LEAVE'): string
{
    app('auth')->forgetGuards();

    return $test->postJson('/api/v1/schedule-exceptions', ['exception_type' => $type, 'starts_at' => $test->monday.'T08:30:00+08:00', 'ends_at' => $test->monday.'T17:00:00+08:00'],
        doctor_now($test))->assertCreated()->json('data.id');
}

function unblock(object $test, string $exceptionId): void
{
    app('auth')->forgetGuards();
    $test->deleteJson("/api/v1/schedule-exceptions/{$exceptionId}", [], doctor_now($test))->assertSuccessful();
}

function doctor_presence(object $test, string $action): void
{
    app('auth')->forgetGuards();
    $body = $action === 'check-in' ? ['clinic_location_id' => $test->locationId] : ['reason' => 'EMERGENCY', 'walkin_disposition' => 'HOLD_FOR_REASSIGNMENT'];
    $test->postJson("/api/v1/presence/{$action}", $body, doctor_now($test))->assertSuccessful();
}

function flag_of(string $id): bool
{
    return (bool) DB::table('appointments')->where('id', $id)->value('needs_rescheduling');
}

function stands_notices(): int
{
    return DB::table('notifications')->where('type', 'appointments.original_time_stands')->count();
}

it('gives a FULL late cancel after a real provider change', function (string $change) {
    $id = paid_booking($this->headers, $this->slots[0]);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila'));
    if ($change === 'check-out') {
        doctor_presence($this, 'check-in');
        doctor_presence($this, 'check-out');
    } else {
        block_monday($this);
    }
    expect(flag_of($id))->toBeTrue();

    act(session_for($this->patient), $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
})->with(['check-out', 'exception']);

it('ends the right once the blocking exception is cancelled', function () {
    $id = late_booking($this);
    $exception = block_monday($this);
    expect(flag_of($id))->toBeTrue();

    unblock($this, $exception);

    $task = DB::table('rescheduling_tasks')->where('appointment_id', $id)->sole();
    expect(flag_of($id))->toBeFalse()
        ->and([$task->status, $task->resolution])->toBe(['RESOLVED', 'CHANGE_UNDONE'])
        ->and(stands_notices())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'appointments.rescheduling_flag_cleared')->where('subject_id', $id)->count())->toBe(1)
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED');
    act(session_for($this->patient), $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'NONE');
});

it('keeps the flag while any other cause remains', function () {
    $id = late_booking($this);
    doctor_presence($this, 'check-in');
    $first = block_monday($this);
    $second = block_monday($this, 'EMERGENCY_LEAVE');

    unblock($this, $first);
    expect(flag_of($id))->toBeTrue();
    doctor_presence($this, 'check-out');
    unblock($this, $second);
    expect(flag_of($id))->toBeTrue()->and(stands_notices())->toBe(0);

    doctor_presence($this, 'check-in');
    expect(flag_of($id))->toBeFalse()->and(stands_notices())->toBe(1);
});

it('does not clear on a check-in while a blocking exception stands', function () {
    $id = late_booking($this);
    doctor_presence($this, 'check-in');
    doctor_presence($this, 'check-out');
    $exception = block_monday($this);

    doctor_presence($this, 'check-in');
    expect(flag_of($id))->toBeTrue();

    unblock($this, $exception);
    expect(flag_of($id))->toBeFalse();
});

it('clears after check-out then check-in, and flags again on the next check-out', function () {
    $id = late_booking($this);
    doctor_presence($this, 'check-in');
    doctor_presence($this, 'check-out');
    // A rebuild is not a return: the doctor is still away.
    app(AvailabilityProjector::class)->refresh($this->doctor->id);
    app(UndoneChanges::class)->clearFor($this->doctor->id);
    expect(flag_of($id))->toBeTrue();

    $this->travel(5)->minutes();
    doctor_presence($this, 'check-in');
    expect(flag_of($id))->toBeFalse()->and(DB::table('rescheduling_tasks')->where('appointment_id', $id)->where('status', '<>', 'RESOLVED')->count())->toBe(0);

    $this->travel(5)->minutes();
    doctor_presence($this, 'check-out');
    expect(flag_of($id))->toBeTrue()->and(DB::table('rescheduling_tasks')->where('appointment_id', $id)->where('status', 'OPEN')->count())->toBe(1);
});

it('keeps the right when the undo comes after the start, and says nothing about a cancelled booking', function () {
    $started = late_booking($this);
    $exception = block_monday($this);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila'));
    $this->doctorNow = null; // the token from before the jump has expired
    unblock($this, $exception);
    expect(flag_of($started))->toBeTrue()->and(stands_notices())->toBe(0);

    DB::table('appointments')->where('id', $started)->update(['status' => 'CANCELLED']);
    $this->travelTo(CarbonImmutable::parse($this->monday.' 07:00', 'Asia/Manila'));
    expect(app(UndoneChanges::class)->clearFor($this->doctor->id))->toBe(0);
});

it('clears when a removed schedule time is restored, and not before', function () {
    $id = late_booking($this, '2027-03-05 10:00');
    DB::table('doctor_schedule_shifts')->where('doctor_service_mode_id', $this->paidMode)->update(['starts_at_local' => '10:00']);
    app(AvailabilityProjector::class)->refresh($this->doctor->id);
    expect(flag_of($id))->toBeTrue();

    DB::table('doctor_schedule_shifts')->where('doctor_service_mode_id', $this->paidMode)->update(['starts_at_local' => '09:00']);
    app(AvailabilityProjector::class)->refresh($this->doctor->id);
    app(Outbox::class)->relay();

    expect(flag_of($id))->toBeFalse()->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('BOOKED');
});

it('gives a guardian the flagged refund right for a dependant after the window (D-22a)', function () {
    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    $id = book($this->headers, take_hold($this->headers, $this->slots[0], ['patient_profile_id' => $childId]))->assertCreated()->json('data.id');
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila'));
    block_monday($this);

    act(session_for($this->patient), $id, 'cancel', ['reason' => 'OTHER'])->assertOk()->assertJsonPath('data.refund_eligibility', 'FULL');
});

it('keeps a flag that no known writer\'s open task accounts for', function (bool $resolvedTask) {
    $id = paid_booking($this->headers, $this->slots[0]);
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    if ($resolvedTask) {
        DB::table('rescheduling_tasks')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $id, 'reason' => 'SCHEDULE_CHANGE', 'status' => 'RESOLVED', 'resolved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(app(UndoneChanges::class)->clearFor($this->doctor->id))->toBe(0)->and(flag_of($id))->toBeTrue()->and(stands_notices())->toBe(0);
})->with(['no task' => false, 'only a resolved task' => true]);

it('keeps the flag when the exception is undone but the time still cannot be offered', function (?string $table, array $change) {
    $id = late_booking($this);
    $exception = block_monday($this);
    DB::table('doctor_schedule_exceptions')->where('id', $exception)->update(['status' => 'CANCELLED', 'cancelled_by' => $this->doctor->user_id, 'cancelled_at' => now()]);
    if ($table !== null) {
        DB::table($table)->update($change);
    }

    app(UndoneChanges::class)->clearFor($this->doctor->id);

    expect(flag_of($id))->toBe($table !== null);
})->with([
    'control: nothing else changed' => [null, []],
    'doctor no longer active' => ['doctor_profiles', ['onboarding_status' => 'VERIFIED']],
    'assignment ended' => ['doctor_clinic_assignments', ['status' => 'ENDED', 'effective_until' => '2027-03-05']],
    'location closed' => ['clinic_locations', ['status' => 'INACTIVE']],
    'service ended' => ['doctor_services', ['status' => 'ENDED', 'effective_until' => '2027-03-05']],
]);

it('clears an online appointment once the doctor-wide exception is cancelled', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    // Booking is in-person only so far: the booked row and its schedule are turned into online ones.
    DB::table('doctor_services')->where('id', DB::table('doctor_service_modes')->where('id', $this->paidMode)->value('doctor_service_id'))->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
    DB::table('doctor_service_modes')->where('id', $this->paidMode)->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
    DB::table('doctor_schedule_shifts')->where('doctor_service_mode_id', $this->paidMode)->update(['clinic_location_id' => null]);
    DB::table('appointments')->where('id', $id)->update(['consultation_type' => 'ONLINE', 'clinic_location_id' => null]);
    $this->travelTo(CarbonImmutable::parse('2027-03-08 08:00', 'Asia/Manila'));
    $exception = block_monday($this);
    expect(flag_of($id))->toBeTrue();

    unblock($this, $exception);

    expect(flag_of($id))->toBeFalse();
});

it('ignores a blocking exception at another location', function () {
    $id = late_booking($this);
    $exception = block_monday($this);
    [, $elsewhere] = clinic_with_manager();
    DB::table('doctor_schedule_exceptions')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $elsewhere, 'exception_type' => 'SICK_LEAVE', 'effect' => 'BLOCK', 'priority' => 2,
        'starts_at' => $this->monday.' 00:00:00+08', 'ends_at' => $this->monday.' 23:59:00+08', 'requested_by' => $this->doctor->user_id, 'status' => 'ACTIVE']);

    unblock($this, $exception);

    expect(flag_of($id))->toBeFalse();
});

it('does not count a check-in at a different location as a return', function () {
    [$clinicId, $elsewhere, $manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$clinicId}/locations/{$elsewhere}/operating-hours", ['hours' => [['day_of_week' => 1, 'opens_at' => '08:00', 'closes_at' => '17:00']]], $manager)->assertOk();
    app('auth')->forgetGuards();
    assign($clinicId, $elsewhere, $manager, doctor_now($this));
    app('auth')->forgetGuards();
    $service = $this->postJson('/api/v1/doctors/me/services', in_person($elsewhere, 0, 'Branch visit'), doctor_now($this))->assertCreated()->json('data.id');
    $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], doctor_now($this))->assertOk();
    $id = late_booking($this);
    $this->doctorNow = null; // the token from before the jump has expired
    doctor_presence($this, 'check-in');
    doctor_presence($this, 'check-out');

    $this->travel(5)->minutes();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/presence/check-in', ['clinic_location_id' => $elsewhere], doctor_now($this))->assertSuccessful();
    app(UndoneChanges::class)->clearFor($this->doctor->id);

    expect(flag_of($id))->toBeTrue()->and(stands_notices())->toBe(0);
});

it('still counts the doctor as away for a time that crosses or ends at midnight', function (string $checkOutAt) {
    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila'));
    doctor_presence($this, 'check-in');
    $this->travelTo(CarbonImmutable::parse($checkOutAt, 'Asia/Manila'));
    $this->doctorNow = null; // the token from before the jump has expired
    doctor_presence($this, 'check-out');
    $away = fn (string $from, string $to) => app(CheckOutAbsence::class)->stillAway($this->doctor->id, $this->locationId,
        CarbonImmutable::parse($from, 'Asia/Manila')->utc(), CarbonImmutable::parse($to, 'Asia/Manila')->utc(), 'Asia/Manila');

    expect($away('2027-03-08 23:40', '2027-03-09 00:10'))->toBeTrue()
        ->and($away('2027-03-09 09:00', '2027-03-09 09:20'))->toBe($checkOutAt > '2027-03-09') // only a check-out on that day reaches it
        ->and($away('2027-03-08 09:00', '2027-03-08 09:20'))->toBeFalse(); // over before the check-out
    if ($checkOutAt < '2027-03-09') {
        expect($away('2027-03-08 23:40', '2027-03-09 00:00'))->toBeTrue();
    }
})->with(['the evening before' => '2027-03-08 20:00', 'just after midnight' => '2027-03-09 00:05']);

it('gives the payment hold and refund eligibility only to callers with payments.view', function () {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $staff = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    app('auth')->forgetGuards();
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    $list = "?as=clinic&clinic_id={$this->clinicId}";

    foreach ([$this->headers, $doctor, $manager] as $entitled) {
        expect(read($entitled, "/{$id}")->assertOk()->json('data.hold_expires_at'))->not->toBeNull();
    }
    expect(read($manager, $list)->json('data.0.hold_expires_at'))->not->toBeNull()
        ->and(read($this->headers, '')->json('data.0.hold_expires_at'))->not->toBeNull()
        ->and(read($doctor, '?as=doctor')->json('data.0.hold_expires_at'))->not->toBeNull();
    foreach ([read($staff, "/{$id}")->assertOk()->json('data'), read($staff, $list)->assertOk()->json('data.0')] as $row) {
        expect($row)->toHaveKeys(['hold_expires_at', 'refund_eligibility'])->and($row['hold_expires_at'])->toBeNull();
    }

    // The write answers follow the same rule. Only a paid booking records an eligibility.
    $paid = paid_booking($this->headers, $this->slots[2]);
    expect(act($staff, $paid, 'cancel', ['reason' => 'OTHER'])->assertOk()->json('data.refund_eligibility'))->toBeNull();
    $recorded = eligibility_of($paid);
    expect($recorded)->not->toBeNull()
        ->and(read($staff, "/{$paid}")->json('data.refund_eligibility'))->toBeNull()
        ->and(read($staff, "{$list}&order=desc")->json('data.0.refund_eligibility'))->toBeNull()
        ->and(read($manager, "{$list}&order=desc")->json('data.0.refund_eligibility'))->toBe($recorded);
    foreach ([$this->headers, $doctor, $manager] as $entitled) {
        expect(read($entitled, "/{$paid}")->json('data.refund_eligibility'))->toBe($recorded);
    }
});

it('flags an open reschedule proposal on the list and the single read, for everyone who sees the appointment', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $other = paid_booking($this->headers, $this->slots[1]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    app('auth')->forgetGuards();
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    $viewers = [[$this->headers, ''], [$doctor, '?as=doctor'], [$staff, "?as=clinic&clinic_id={$this->clinicId}"]];
    $assertFlag = function (bool $expected) use ($viewers, $id, $other) {
        foreach ($viewers as [$headers, $list]) {
            expect(collect(read($headers, $list)->assertOk()->json('data'))->pluck('has_open_reschedule_proposal', 'id')->sortKeys()->all())->toBe(collect([$id => $expected, $other => false])->sortKeys()->all())
                ->and(read($headers, "/{$id}")->assertOk()->json('data.has_open_reschedule_proposal'))->toBe($expected);
        }
    };
    $assertFlag(false);

    $answer = propose($staff, $id, $this->slots[4])->assertCreated()->json('data');
    // The write answer to staff carries no payment fields either.
    expect($answer['has_open_reschedule_proposal'])->toBeTrue()->and($answer['hold_expires_at'])->toBeNull()->and($answer['refund_eligibility'])->toBeNull();
    $assertFlag(true);

    answer($this->headers, $id, $answer['reschedule_proposal']['id'], 'decline')->assertOk()->assertJsonPath('data.has_open_reschedule_proposal', false);
    $assertFlag(false);

    $offer = function (int $slot) use ($staff, $id, $assertFlag): string {
        $proposal = propose($staff, $id, $this->slots[$slot])->assertCreated()->json('data.reschedule_proposal.id');
        $assertFlag(true);

        return $proposal;
    };
    answer($staff, $id, $offer(4), 'withdraw')->assertOk();
    $assertFlag(false);

    answer($this->headers, $id, $offer(4), 'accept')->assertOk();
    $assertFlag(false);

    // Expired but not yet marked by the job: no longer open.
    $offer(5);
    DB::table('appointment_reschedule_proposals')->where('status', 'PENDING')->update(['expires_at' => now()]);
    $assertFlag(false);

    // A cancellation supersedes the open proposal.
    $offer(6);
    act($this->headers, $id, 'cancel', ['reason' => 'OTHER'])->assertOk();
    $assertFlag(false);
});

it('shows the flag and the cancellation preview to a guardian, and neither row nor read to unrelated providers', function () {
    app('auth')->forgetGuards();
    $childId = $this->postJson('/api/v1/patients/me/dependents', ['first_name' => 'Lia', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'sex' => 'FEMALE', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => config('mediconnect.dependents.guardian_attestation_version')], keyed($this->headers))->assertCreated()->json('data.id');
    $id = book($this->headers, take_hold($this->headers, $this->slots[0], ['patient_profile_id' => $childId]))->assertCreated()->json('data.id');
    DB::table('appointment_slot_reservations')->where('appointment_id', $id)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    propose($staff, $id, $this->slots[2])->assertCreated()->assertJsonMissingPath('data.cancellation_preview');

    expect(read($this->headers, '')->assertOk()->json('data.0.has_open_reschedule_proposal'))->toBeTrue();
    $detail = read($this->headers, "/{$id}")->assertOk()->json('data');
    // Confirmed with no captured payment: entitled, but there is no money to ask for.
    expect($detail['has_open_reschedule_proposal'])->toBeTrue()
        ->and($detail['cancellation_preview'])->toBe(['refund_eligibility' => 'FULL', 'refund_request_amount' => null, 'free_cancel_until' => '2027-03-07T01:00:00Z']);

    app('auth')->forgetGuards();
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/clinics/{$this->clinicId}/locations", ['name' => 'Branch', 'address_line1' => '1 Rizal St', 'city' => 'Pasig', 'postal_code' => '1600', 'phone' => '+63 2 8000 0000'], $manager)->assertCreated();
    $branch = (string) DB::table('clinic_locations')->where('clinic_id', $this->clinicId)->where('name', 'Branch')->value('id');
    app('auth')->forgetGuards();
    $elsewhere = clinic_member($this->clinicId, Role::ClinicStaff, $branch)[1];
    app('auth')->forgetGuards();
    $otherDoctor = verified_doctor('7654321', 'ACTIVE')[1];

    expect(read($elsewhere, "?as=clinic&clinic_id={$this->clinicId}")->assertOk()->json('data'))->toBe([])
        ->and(read($otherDoctor, '?as=doctor')->assertOk()->json('data'))->toBe([]);
    read($elsewhere, "/{$id}")->assertNotFound();
    read($otherDoctor, "/{$id}")->assertNotFound();

    Dependent::query()->where('dependent_patient_profile_id', $childId)->update(['authorization_status' => 'REVOKED', 'revoked_at' => now()]);
    read($this->headers, "/{$id}")->assertNotFound();
});

it('gives no cancellation preview to providers, on lists, or once the patient may not cancel', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    app('auth')->forgetGuards();
    $manager = clinic_member($this->clinicId, Role::ClinicManager)[1];
    app('auth')->forgetGuards();
    $doctor = session_for(User::findOrFail($this->doctor->user_id));

    foreach ([$staff, $manager, $doctor] as $provider) {
        $data = read($provider, "/{$id}")->assertOk()->json('data');
        expect($data['allowed_actions'])->toContain('cancel')->and($data)->toHaveKey('cancellation_preview', null);
    }
    expect(read($this->headers, '')->assertOk()->json('data.0'))->not->toHaveKey('cancellation_preview');

    $free = book($this->headers, take_hold($this->headers, $this->freeSlots[0]))->assertCreated()->json('data.id');
    expect(read($this->headers, "/{$free}")->json('data.cancellation_preview'))->toBe(['refund_eligibility' => null, 'refund_request_amount' => null, 'free_cancel_until' => null]);

    $this->travelTo(CarbonImmutable::parse($this->monday.' 09:00', 'Asia/Manila')); // the start
    $patient = session_for($this->patient);
    expect(read($patient, "/{$id}")->assertOk()->json('data'))->toHaveKey('cancellation_preview', null);
});

it('reads open proposals once per list page, not per row', function () {
    paid_booking($this->headers, $this->slots[0]);
    paid_booking($this->headers, $this->slots[1]);
    DB::enableQueryLog();
    read($this->headers, '')->assertOk()->assertJsonCount(2, 'data');

    // The other statement naming the table is the sub-select that leaves proposal holds out of hold_expires_at.
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_starts_with($sql, 'select "appointment_id" from "appointment_reschedule_proposals"')))->toHaveCount(1);
});

it('gives a clinic staff caller exactly these appointment fields (whitelist)', function () {
    $id = paid_booking($this->headers, $this->slots[0]);
    $staff = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId)[1];
    propose($staff, $id, $this->slots[2])->assertCreated();
    $keys = fn (array $row) => collect($row)->keys()->sort()->values()->all();
    $sorted = fn (string ...$names) => collect($names)->sort()->values()->all();
    $fields = ['id', 'reference_code', 'status', 'consultation_type', 'starts_at', 'ends_at', 'timezone', 'patient', 'doctor', 'location', 'service', 'payer_type', 'fee',
        'hold_expires_at', 'cancelled_by_party', 'cancellation_reason', 'refund_eligibility', 'needs_rescheduling', 'checked_in_at', 'has_open_reschedule_proposal', 'reservation_fee_waived_by_clinic'];
    $nested = function (array $row) use ($keys, $sorted) {
        expect($keys($row['patient']))->toBe($sorted('id', 'first_name', 'last_name'))
            ->and($keys($row['doctor']))->toBe($sorted('id', 'display_name'))
            ->and($keys($row['location']))->toBe($sorted('id', 'name', 'clinic_id', 'clinic_name'))
            ->and($keys($row['service']))->toBe($sorted('id', 'name'))
            ->and($keys($row['fee']))->toBe($sorted('amount', 'currency'));
    };

    $row = read($staff, "?as=clinic&clinic_id={$this->clinicId}")->assertOk()->json('data.0');
    expect($keys($row))->toBe($sorted(...$fields));
    $nested($row);

    $detail = read($staff, "/{$id}")->assertOk()->json('data');
    expect($keys($detail))->toBe($sorted(...$fields, ...['history', 'allowed_actions', 'reschedule_proposal', 'doctor_service_mode_id', 'cancellation_preview', 'coverage', 'clinic_payment']))
        ->and($detail['cancellation_preview'])->toBeNull()
        ->and($keys($detail['reschedule_proposal']))->toBe($sorted('id', 'proposed_by', 'starts_at', 'ends_at', 'expires_at', 'free_cancel_until_if_accepted'));
    $nested($detail);

    // History carries codes only: no actor identity, no free text.
    act($staff, $id, 'cancel', ['reason' => 'CLINIC_CLOSED'])->assertOk();
    $history = read($staff, "/{$id}")->assertOk()->json('data.history');
    foreach ($history as $entry) {
        expect($keys($entry))->toBe($sorted('from_status', 'to_status', 'actor_type', 'reason', 'occurred_at'))
            ->and($entry['reason'] ?? 'NONE')->toMatch('/^[A-Z_]+$/');
    }
    expect(collect($history)->last()['reason'])->toBe('CLINIC_CLOSED');
});

it('keeps an existing booking and its terms when the clinic saves new booking settings', function () {
    $id = book($this->headers, take_hold($this->headers, $this->slots[0]))->assertCreated()->json('data.id');
    $row = fn (): array => (array) DB::table('appointments')->where('id', $id)->first();
    $before = $row();
    [, $manager] = clinic_member($this->clinicId, Role::ClinicManager);

    $this->putJson("/api/v1/clinics/{$this->clinicId}/booking-policies", ['scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId, 'expected_version' => 0,
        'approval_mode' => 'MANUAL', 'pay_at_clinic' => true, 'cancellation_rule' => 'NON_REFUNDABLE', 'reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true], keyed($manager))->assertOk();
    $this->travel(5)->seconds();

    // The next booking is as before too: nothing reads the settings yet.
    $next = book($this->headers, take_hold($this->headers, $this->slots[1]))->assertCreated()->json('data');
    expect($row())->toBe($before)
        ->and($next['status'])->toBe('PENDING_PAYMENT')->and($next['fee'])->toBe(['amount' => 65000, 'currency' => 'PHP'])
        ->and(DB::table('appointments')->where('id', $next['id'])->value('policy_snapshot'))->toBe($before['policy_snapshot']);
});
