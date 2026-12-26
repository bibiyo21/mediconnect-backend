<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Jobs\ExpireUnansweredBookings;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Jobs\ExpireSlotReservations;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Booking fees increment 6 (docs/decisions/booking-fees-design.md sections 3, 4 and 8): a clinic approves or declines an unpaid booking,
 * and a job ends the wait at the deadline. Behind the increment 5 switch. Only a booking with nothing due online can wait; today that is a
 * free self-pay visit.
 */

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
    $paid = $mode(in_person($this->locationId, 65000));
    $free = $mode(in_person($this->locationId, 0, 'Free follow-up'));
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 20, 'buffer_minutes' => 5];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($paid, '09:00', '12:00'), $shift($free, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $slots = fn (string $mode) => DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->where('doctor_service_mode_id', $mode)->orderBy('starts_at')->pluck('id')->all();
    $this->slots = $slots($paid);
    $this->freeSlots = $slots($free);
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
});

function approval_switch(bool $on = true): void
{
    app(Settings::class)->set('booking.clinic_settings_enabled', $on);
}

/** The switch on and the clinic set to approve by hand. */
function approval_manual(): void
{
    approval_switch();
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => test()->locationId,
        'effective_from' => '2027-01-01 00:00:00+00', 'approval_mode' => 'MANUAL']);
}

function approval_hold(array $headers, string $slotId): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => $slotId], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

function approval_terms(array $headers, string $hold, string $query = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms{$query}", $headers);
}

function approval_book(array $headers, string $hold, ?string $accepted = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', ...($accepted === null ? [] : ['accepted_terms' => $accepted])],
        [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

/** A free booking that waits for the clinic; returns its id. */
function approval_waiting(int $slot = 0, ?array $headers = null): string
{
    $headers ??= test()->headers;
    $hold = approval_hold($headers, test()->freeSlots[$slot]);

    return approval_book($headers, $hold, approval_terms($headers, $hold)->assertOk()->json('data.terms_hash'))
        ->assertCreated()->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->json('data.id');
}

function approval_answer(string $id, string $answer, array $headers, ?string $key = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/{$answer}", [], [...$headers, 'Idempotency-Key' => $key ?? (string) Str::uuid7()]);
}

function approval_show(string $id, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/appointments/{$id}", $headers);
}

function approval_run_job(): void
{
    app()->call([new ExpireUnansweredBookings, 'handle']);
}

function approval_row(string $id): stdClass
{
    return DB::table('appointments')->where('id', $id)->sole();
}

/** @return list<string> the titles and bodies of the user's notices about this appointment, oldest first */
function approval_notices(string $userId, string $type): array
{
    return DB::table('notifications')->where('notifiable_id', $userId)->where('type', $type)->orderBy('created_at')->get()
        ->map(fn (stdClass $n) => (string) $n->data)->all();
}

function approval_slot_status(string $id): string
{
    return DB::table('doctor_availability_slots')->where('id', $id)->value('status');
}

it('leaves every booking as today while the switch is off, whatever the clinic set', function () {
    approval_manual();
    approval_switch(false);
    $hold = approval_hold($this->headers, $this->freeSlots[0]);
    approval_terms($this->headers, $hold)->assertNotFound();

    $id = approval_book($this->headers, $hold)->assertCreated()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonMissingPath('data.confirm_by')->json('data.id');

    expect(approval_row($id)->confirm_by)->toBeNull();
});

it('confirms a free booking at once in automatic mode, and for a client that sends no accepted_terms where the clinic set nothing', function () {
    approval_switch();
    approval_book($this->headers, approval_hold($this->headers, $this->freeSlots[0]))->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');

    approval_manual();
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'AUTO']);
    $hold = approval_hold($this->headers, $this->freeSlots[1]);
    $terms = approval_terms($this->headers, $hold)->assertOk()->assertJsonPath('data.approval_mode', 'AUTO')->json('data');
    approval_book($this->headers, $hold, $terms['terms_hash'])->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');
});

it('leaves an HMO visit out of approval, and asks it of a priced visit once that is paid', function () {
    approval_manual();
    $hold = approval_hold($this->headers, $this->slots[0]);
    approval_terms($this->headers, $hold, '?payer_type=HMO')->assertOk()->assertJsonPath('data.approval_mode', 'AUTO');
    $terms = approval_terms($this->headers, $hold)->assertOk()->assertJsonPath('data.approval_mode', 'MANUAL')->json('data');

    $id = approval_book($this->headers, $hold, $terms['terms_hash'])->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT')->json('data.id');

    expect(approval_row($id)->confirm_by)->toBeNull();
});

it('books a free visit as waiting for the clinic, holding the time until the deadline', function () {
    approval_manual();
    $hold = approval_hold($this->headers, $this->freeSlots[0]);
    $terms = approval_terms($this->headers, $hold)->assertOk()->assertJsonPath('data.approval_mode', 'MANUAL')->json('data');

    $data = approval_book($this->headers, $hold, $terms['terms_hash'])->assertCreated()->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->json('data');

    $row = approval_row($data['id']);
    $deadline = CarbonImmutable::now()->addHours(24);
    expect(CarbonImmutable::parse($row->confirm_by)->equalTo($deadline))->toBeTrue()
        ->and($data['confirm_by'])->toBe($deadline->utc()->toIso8601ZuluString())
        ->and($data['hold_expires_at'])->toBeNull()
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('CONVERTED')
        ->and(approval_slot_status($this->freeSlots[0]))->toBe('BOOKED')
        ->and(DB::table('appointment_terms')->where('appointment_id', $data['id'])->value('approval_mode'))->toBe('MANUAL')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $data['id'])->pluck('to_status')->all())->toBe(['PENDING_CONFIRMATION']);
    [$notice] = approval_notices($this->patient->id, 'appointments.booking_created');
    expect($notice)->toContain('not confirmed until the clinic approves')->not->toContain('Free follow-up')->not->toContain('Payment');
    // Nobody else can take the time meanwhile, and the hold job does not end the booking.
    $other = session_for(patient_account());
    $this->postJson('/api/v1/availability/holds', ['slot_id' => $this->freeSlots[0]], [...$other, 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(409);
    $this->travel(1)->hours();
    app()->call([new ExpireSlotReservations, 'handle']);
    expect(approval_row($data['id'])->status)->toBe('PENDING_CONFIRMATION');
});

it('gives the clinic no longer than until the booking notice before the start', function () {
    approval_manual();
    $startsAt = CarbonImmutable::parse((string) DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->value('starts_at'));
    $this->travelTo($startsAt->subHours(3));
    $this->headers = session_for($this->patient);

    $id = approval_waiting();

    expect(CarbonImmutable::parse(approval_row($id)->confirm_by)->equalTo($startsAt->subMinutes(60)))->toBeTrue();
});

it('counts a closure entered as a schedule exception as closed, in booking and offered times alike (review book9 B-1)', function (bool $everyPlace, string $type = 'CLINIC_CLOSURE') {
    approval_manual();
    $this->travelTo(CarbonImmutable::parse('2027-03-05 18:00', 'Asia/Manila')); // Friday, after closing; Sunday has no hours
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/schedule-exceptions', ['exception_type' => $type, 'starts_at' => '2027-03-06T00:00:00+08:00', 'ends_at' => '2027-03-06T23:59:00+08:00',
        ...($everyPlace ? [] : ['clinic_location_id' => $this->locationId])], session_for(User::query()->findOrFail($this->doctor->user_id)))->assertCreated();
    $this->headers = session_for($this->patient);

    // The clinic opens again on Monday at 08:00, so its open hour ends at 09:00: with the hour of booking notice, nothing before 10:00.
    $offered = collect($this->getJson("/api/v1/doctors/{$this->doctor->id}/availability?from=2027-03-08&to=2027-03-08")->assertOk()->json('data'))->min('starts_at');
    expect(CarbonImmutable::parse($offered)->gte(CarbonImmutable::parse('2027-03-08 10:00', 'Asia/Manila')))->toBeTrue();

    expect(CarbonImmutable::parse(approval_row(approval_waiting())->confirm_by)->equalTo(CarbonImmutable::parse('2027-03-08 09:00', 'Asia/Manila')))->toBeTrue();
})->with(['for this location' => [false], 'for every place' => [true],
    'a public holiday here (review book13a B-1)' => [false, 'PUBLIC_HOLIDAY'], 'a public holiday everywhere' => [true, 'PUBLIC_HOLIDAY']]);

it('counts special hours on a public holiday as open, at the same place (review book13a B-1)', function () {
    approval_manual();
    $this->travelTo(CarbonImmutable::parse('2027-03-05 18:00', 'Asia/Manila'));
    $doctor = session_for(User::query()->findOrFail($this->doctor->user_id));
    $mode = DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->value('doctor_service_mode_id');
    foreach ([['exception_type' => 'PUBLIC_HOLIDAY', 'starts_at' => '2027-03-06T00:00:00+08:00', 'ends_at' => '2027-03-06T23:59:00+08:00'],
        ['exception_type' => 'SPECIAL_HOURS', 'doctor_service_mode_id' => $mode, 'starts_at' => '2027-03-06T08:00:00+08:00', 'ends_at' => '2027-03-06T12:00:00+08:00']] as $exception) {
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/schedule-exceptions', ['clinic_location_id' => $this->locationId, ...$exception], $doctor)->assertCreated();
    }
    $this->headers = session_for($this->patient);

    // The open hour fits into Saturday morning, so the usual day of waiting decides.
    expect(CarbonImmutable::parse(approval_row(approval_waiting())->confirm_by)->equalTo(CarbonImmutable::parse('2027-03-06 18:00', 'Asia/Manila')))->toBeTrue();
});

it('does not book a time that is too close for the clinic to approve', function () {
    approval_manual();
    $startsAt = CarbonImmutable::parse((string) DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->value('starts_at'));
    // The clinic needs an open hour before the booking notice of an hour: two hours and a few minutes is just enough.
    $this->travelTo($startsAt->subMinutes(125));
    $this->headers = session_for($this->patient);
    $hold = approval_hold($this->headers, $this->freeSlots[0]);
    $hash = approval_terms($this->headers, $hold)->assertOk()->json('data.terms_hash');
    $this->travel(6)->minutes();

    approval_terms($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    approval_book($this->headers, $hold, $hash)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect(DB::table('appointments')->count())->toBe(0);
});

it('confirms on approval, once, and records who did it', function (Closure $approver) {
    approval_manual();
    $id = approval_waiting();
    [$userId, $headers, $actorType] = $approver();
    $key = (string) Str::uuid7();

    approval_show($id, $headers)->assertOk()->assertJsonPath('data.allowed_actions', fn (array $actions) => in_array('approve', $actions, true) && in_array('decline', $actions, true));
    approval_answer($id, 'approve', $headers, $key)->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonMissingPath('data.confirm_by');
    approval_answer($id, 'approve', $headers, $key)->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    foreach (['approve', 'decline'] as $again) {
        approval_answer($id, $again, $headers)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')
            ->assertJsonPath('reason_code', 'not_waiting_approval')->assertJsonPath('errors.current_status', ['CONFIRMED']);
    }

    $history = DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'CONFIRMED')->sole();
    $audit = DB::table('audit_logs')->where('action', 'appointments.approved')->sole();
    expect($history->actor_id)->toBe($userId)->and($history->actor_type)->toBe($actorType)
        ->and($audit->subject_id)->toBe($id)->and($audit->clinic_id)->toBe($this->clinicId)
        ->and(approval_notices($this->patient->id, 'appointments.confirmed'))->toHaveCount(1)
        ->and(approval_notices($this->patient->id, 'appointments.confirmed')[0])->toContain('clinic approved')
        ->and(approval_slot_status($this->freeSlots[0]))->toBe('BOOKED');
    // The deadline no longer matters.
    $this->travel(48)->hours();
    approval_run_job();
    expect(approval_row($id)->status)->toBe('CONFIRMED');
})->with([
    'the clinic manager' => [fn () => [DB::table('clinic_members')->where('clinic_id', test()->clinicId)->value('user_id'), test()->manager, 'STAFF']],
    'staff of the location' => [function () {
        [$user, $headers] = clinic_member(test()->clinicId, Role::ClinicStaff, test()->locationId);

        return [$user->id, $headers, 'STAFF'];
    }],
    'the doctor of the booking' => [fn () => [test()->doctor->user_id, test()->doctorHeaders, 'DOCTOR']],
]);

it('cancels on decline, releases the time and asks for no refund', function () {
    approval_manual();
    $id = approval_waiting();

    approval_answer($id, 'decline', $this->manager)->assertOk()->assertJsonPath('data.status', 'CANCELLED')
        ->assertJsonPath('data.cancelled_by_party', 'CLINIC')->assertJsonPath('data.cancellation_reason', 'BOOKING_DECLINED')->assertJsonPath('data.refund_eligibility', null);

    $audit = DB::table('audit_logs')->where('action', 'appointments.declined')->sole();
    [$notice] = approval_notices($this->patient->id, 'appointments.declined');
    expect($audit->subject_id)->toBe($id)->and($audit->clinic_id)->toBe($this->clinicId)
        ->and($notice)->toContain('did not approve')->not->toContain('Free follow-up')
        ->and(approval_slot_status($this->freeSlots[0]))->toBe('OPEN')
        ->and(DB::table('refunds')->count())->toBe(0);
    approval_answer($id, 'approve', $this->manager)->assertStatus(409)->assertJsonPath('errors.current_status', ['CANCELLED']);
    approval_hold($this->headers, $this->freeSlots[0]);
});

it('refuses the reason of a decline on the cancel endpoint', function () {
    approval_manual();
    $id = approval_waiting();
    app('auth')->forgetGuards();

    $this->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'BOOKING_DECLINED'], [...$this->manager, 'Idempotency-Key' => (string) Str::uuid7()])->assertStatus(422);

    expect(approval_row($id)->status)->toBe('PENDING_CONFIRMATION');
});

it('lets only the clinic of the location and the doctor of the booking answer', function (string $answer) {
    approval_manual();
    $id = approval_waiting();
    [, , $otherManager] = clinic_with_manager('Reyes Clinic');
    [, $elsewhere] = clinic_member($this->clinicId, Role::ClinicStaff, add_location($this->clinicId, $this->manager));
    [, $otherDoctor] = verified_doctor('7654321', 'ACTIVE');

    approval_answer($id, $answer, [])->assertUnauthorized();
    approval_answer($id, $answer, $this->headers)->assertForbidden();
    approval_answer($id, $answer, session_for(patient_account()))->assertForbidden();
    approval_answer($id, $answer, $otherManager)->assertNotFound();
    approval_answer($id, $answer, $elsewhere)->assertNotFound();
    approval_answer($id, $answer, $otherDoctor)->assertNotFound();
    approval_answer($id, $answer, bearer(enroll_mfa(account(Role::FinanceOfficer))[2]))->assertForbidden();
    approval_answer($id, $answer, bearer(enroll_mfa(account(Role::SuperAdmin))[2]))->assertForbidden();
    approval_answer((string) Str::uuid7(), $answer, $this->manager)->assertNotFound();

    expect(approval_row($id)->status)->toBe('PENDING_CONFIRMATION');
})->with(['approve', 'decline']);

it('lets nobody answer their own or their dependant\'s booking', function () {
    approval_manual();
    $id = approval_waiting();
    // The patient also works at the clinic.
    grant_role($this->patient, Role::ClinicStaff);
    (new ClinicMember)->forceFill(['clinic_id' => $this->clinicId, 'user_id' => $this->patient->id, 'member_role' => 'CLINIC_STAFF', 'status' => 'ACTIVE', 'joined_at' => now()])->save();
    $headers = session_for($this->patient->refresh());

    approval_answer($id, 'approve', $headers)->assertForbidden();
    approval_answer($id, 'decline', $headers)->assertForbidden();
    expect(array_intersect(approval_show($id, $headers)->json('data.allowed_actions'), ['approve', 'decline']))->toBe([]);
});

it('lets whoever made the booking answer it in no other capacity, and does not count it as waiting for them (review book12 B-2)', function () {
    approval_manual();
    $id = approval_waiting();
    [$member, $headers] = clinic_member($this->clinicId, Role::ClinicStaff);
    // As if they had booked it for a person they no longer act for.
    DB::table('appointments')->where('id', $id)->update(['booked_by_user_id' => $member->id]);

    approval_answer($id, 'approve', $headers)->assertForbidden();
    approval_answer($id, 'decline', $headers)->assertForbidden();
    expect(approval_show($id, $headers)->json('data.allowed_actions'))->toBe([])
        ->and(approval_awaiting($headers)->assertOk()->json('data.count'))->toBe(0);
    [, $colleague] = clinic_member($this->clinicId, Role::ClinicStaff);
    expect(approval_awaiting($colleague)->assertOk()->json('data.count'))->toBe(1);
    approval_answer($id, 'approve', $colleague)->assertOk();
});

it('ends the wait at the deadline: the booking expires, the time reopens, and both sides are told once', function () {
    approval_manual();
    $id = approval_waiting();
    $deadline = CarbonImmutable::parse(approval_row($id)->confirm_by);

    $this->travelTo($deadline->subSecond());
    approval_run_job();
    expect(approval_row($id)->status)->toBe('PENDING_CONFIRMATION');

    $this->travelTo($deadline);
    [, $manager] = clinic_member($this->clinicId, Role::ClinicManager);
    // Not yet swept: an answer is already too late.
    approval_answer($id, 'approve', $manager)->assertStatus(409)->assertJsonPath('reason_code', 'approval_deadline_passed');
    approval_answer($id, 'decline', $manager)->assertStatus(409)->assertJsonPath('reason_code', 'approval_deadline_passed');
    expect(array_intersect(approval_show($id, $manager)->json('data.allowed_actions'), ['approve', 'decline']))->toBe([]);

    approval_run_job();
    approval_run_job();

    $history = DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'EXPIRED')->sole();
    $audit = DB::table('audit_logs')->where('action', 'appointments.status_changed')->where('subject_id', $id)->sole();
    $notices = approval_notices($this->patient->id, 'appointments.expired');
    expect(approval_row($id)->status)->toBe('EXPIRED')
        ->and($history->actor_type)->toBe('SYSTEM')->and($history->reason)->toBe('APPROVAL_EXPIRED')->and($history->actor_id)->toBeNull()
        ->and($audit->actor_user_id)->toBeNull()
        ->and($notices)->toHaveCount(1)->and($notices[0])->toContain('did not answer')
        ->and(approval_notices($this->doctor->user_id, 'appointments.expired'))->toHaveCount(1)
        ->and(approval_slot_status($this->freeSlots[0]))->toBe('OPEN');
    approval_answer($id, 'approve', $manager)->assertStatus(409)->assertJsonPath('reason_code', 'not_waiting_approval')->assertJsonPath('errors.current_status', ['EXPIRED']);
});

it('answers and expires waiting bookings also after the switch is turned off again', function () {
    approval_manual();
    $approved = approval_waiting();
    $expired = approval_waiting(1);
    approval_switch(false);

    approval_answer($approved, 'approve', $this->manager)->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    $this->travel(25)->hours();
    approval_run_job();

    expect(approval_row($expired)->status)->toBe('EXPIRED')->and(approval_row($approved)->status)->toBe('CONFIRMED');
});

it('lets the patient cancel while waiting with nothing to refund, but not move it or check in', function () {
    approval_manual();
    $id = approval_waiting();
    $show = approval_show($id, $this->headers)->assertOk()->json('data');
    expect($show['allowed_actions'])->toBe(['cancel'])->and($show['cancellation_preview'])->toMatchArray(['refund_eligibility' => null, 'refund_request_amount' => null]);
    approval_answer($id, 'check-in', $this->manager)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$id}/reschedule", ['reservation_id' => approval_hold($this->headers, $this->freeSlots[1])], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_not_confirmed');
    app('auth')->forgetGuards();

    $this->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'NO_LONGER_NEEDED'], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.refund_eligibility', null)->assertJsonMissingPath('data.confirm_by');

    expect(approval_slot_status($this->freeSlots[0]))->toBe('OPEN');
    approval_answer($id, 'approve', $this->manager)->assertStatus(409)->assertJsonPath('errors.current_status', ['CANCELLED']);
});

it('refuses a waiting self-pay booking without a deadline, by direct SQL', function () {
    approval_manual();
    $id = approval_waiting();

    expect(fn () => DB::transaction(fn () => DB::table('appointments')->where('id', $id)->update(['confirm_by' => null])))->toThrow(QueryException::class, 'appointments_confirm_by_check');
});

it('lists the clinic\'s waiting bookings with their deadlines in the same number of queries for one as for several', function () {
    approval_manual();
    approval_waiting();
    $queries = function (int $rows): int {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = test()->getJson('/api/v1/appointments?as=clinic&status=PENDING_CONFIRMATION&clinic_id='.test()->clinicId, test()->manager)->assertOk()->json('data');
        DB::disableQueryLog();
        expect($data)->toHaveCount($rows)->and(array_column($data, 'confirm_by'))->not->toContain(null);

        return count(DB::getQueryLog());
    };
    $one = $queries(1);
    approval_waiting(1);
    approval_waiting(2, session_for(patient_account()));

    expect($queries(3))->toBe($one);
});

/* Review book6 findings A-1 to A-3. */

function approval_move(string $id, string $hold, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson("/api/v1/appointments/{$id}/reschedule", ['reservation_id' => $hold], [...$headers, 'Idempotency-Key' => (string) Str::uuid7()]);
}

it('A-1: does not let the patient move a time the clinic approved, but lets the clinic propose one', function () {
    approval_manual();
    $id = approval_waiting();
    approval_answer($id, 'approve', $this->manager)->assertOk();
    $startsAt = approval_row($id)->starts_at;

    $show = approval_show($id, $this->headers)->assertOk()->json('data');
    expect($show['allowed_actions'])->toContain('cancel')->not->toContain('reschedule');
    approval_move($id, approval_hold($this->headers, $this->freeSlots[1]), $this->headers)
        ->assertStatus(409)->assertJsonPath('reason_code', 'reschedule_needs_approval');
    expect(approval_row($id)->starts_at)->toBe($startsAt)->and(approval_slot_status($this->freeSlots[0]))->toBe('BOOKED');

    app('auth')->forgetGuards();
    $proposal = $this->postJson("/api/v1/appointments/{$id}/reschedule-proposals", ['slot_id' => $this->freeSlots[2]], [...$this->manager, 'Idempotency-Key' => (string) Str::uuid7()])
        ->assertCreated()->json('data.reschedule_proposal.id');
    app('auth')->forgetGuards();
    $this->postJson("/api/v1/appointments/{$id}/reschedule-proposals/{$proposal}/accept", [], [...$this->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertOk();

    expect(approval_row($id)->starts_at)->not->toBe($startsAt)->and(approval_slot_status($this->freeSlots[0]))->toBe('OPEN');
    // The new time is the clinic's own; the patient still cannot move it elsewhere.
    expect(approval_show($id, $this->headers)->json('data.allowed_actions'))->not->toContain('reschedule');
});

it('A-2: tells the members of the location who can answer that a request waits, and nobody else', function () {
    approval_manual();
    [$staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);
    [$clinicWide] = clinic_member($this->clinicId, Role::ClinicManager);
    [$removed] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId, 'REMOVED');
    $otherLocation = (string) Str::uuid7();
    DB::table('clinic_locations')->insert(['id' => $otherLocation, 'clinic_id' => $this->clinicId, 'name' => 'Annex', 'address_line1' => '2 Side St', 'city' => 'Pasig', 'timezone' => 'Asia/Manila',
        'created_at' => now(), 'updated_at' => now()]);
    [$elsewhere] = clinic_member($this->clinicId, Role::ClinicStaff, $otherLocation);
    [, $otherClinicManager] = clinic_with_manager('Other Clinic');
    $managerId = DB::table('clinic_members')->where('clinic_id', $this->clinicId)->orderBy('joined_at')->orderBy('id')->pluck('user_id')->all();
    app('auth')->forgetGuards();

    approval_waiting();

    foreach ([$staff, $clinicWide] as $member) {
        [$notice] = approval_notices($member->id, 'appointments.booking_created');
        expect(approval_notices($member->id, 'appointments.booking_created'))->toHaveCount(1)
            ->and($notice)->toContain('waiting for approval')->not->toContain('Free follow-up')->not->toContain('Maria');
    }
    expect(approval_notices($removed->id, 'appointments.booking_created'))->toBe([])
        ->and(approval_notices($elsewhere->id, 'appointments.booking_created'))->toBe([]);
    $told = DB::table('notifications')->where('type', 'appointments.booking_created')->pluck('notifiable_id')->all();
    // The patient, the doctor, and the three members of the location (the first manager and the two added).
    expect($told)->toHaveCount(5)->and(array_unique($told))->toHaveCount(5);
});

it('A-2: tells the clinic nothing about a booking that is confirmed at once', function () {
    approval_manual();
    [$staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);
    DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'AUTO']);
    $hold = approval_hold($this->headers, $this->freeSlots[0]);
    approval_book($this->headers, $hold, approval_terms($this->headers, $hold)->json('data.terms_hash'))->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');

    expect(approval_notices($staff->id, 'appointments.booking_created'))->toBe([]);
});

/** The doctor's leave over the whole day of the free times; returns the exception id. */
function approval_leave(): string
{
    app('auth')->forgetGuards();
    $id = test()->postJson('/api/v1/schedule-exceptions', ['exception_type' => 'SICK_LEAVE', 'starts_at' => '2027-03-08T00:00:00+08:00', 'ends_at' => '2027-03-08T23:59:00+08:00'],
        session_for(User::query()->findOrFail(test()->doctor->user_id)))->assertCreated()->json('data.id');
    app('auth')->forgetGuards();

    return $id;
}

it('A-3: says that the time may have to change when a flagged booking is approved', function () {
    approval_manual();
    $id = approval_waiting();
    approval_leave();
    expect((bool) approval_row($id)->needs_rescheduling)->toBeTrue();

    approval_answer($id, 'approve', $this->manager)->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

    [$notice] = approval_notices($this->patient->id, 'appointments.confirmed');
    expect($notice)->toContain('time may have to change')->not->toContain('It is confirmed');
});

it('A-3: does not tell a patient who still waits that the appointment keeps its time', function () {
    approval_manual();
    $waiting = approval_waiting();
    $confirmed = approval_waiting(1);
    approval_answer($confirmed, 'approve', $this->manager)->assertOk();
    $exception = approval_leave();

    $this->deleteJson("/api/v1/schedule-exceptions/{$exception}", [], session_for(User::query()->findOrFail($this->doctor->user_id)))->assertSuccessful();

    expect((bool) approval_row($waiting)->needs_rescheduling)->toBeFalse()->and((bool) approval_row($confirmed)->needs_rescheduling)->toBeFalse();
    $notices = DB::table('notifications')->where('type', 'appointments.original_time_stands')->where('notifiable_id', $this->patient->id)->get();
    expect($notices)->toHaveCount(1)->and((string) $notices->first()->data)->toContain($confirmed);
});

/* GET /appointments/awaiting-answer (review admin-approval, answer 3). */

function approval_awaiting(array $headers, string $query = ''): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson('/api/v1/appointments/awaiting-answer'.$query, $headers);
}

/** Copies of a waiting booking, each at its own time and deadline, written straight to the database. */
function approval_copies(string $id, int $count): void
{
    $row = (array) approval_row($id);
    $start = CarbonImmutable::parse($row['starts_at']);
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = [...$row, 'id' => (string) Str::uuid7(), 'reference_code' => 'MCCOPY'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'doctor_availability_slot_id' => null,
            'starts_at' => $start->addDays($i), 'ends_at' => $start->addDays($i)->addMinutes(20), 'confirm_by' => CarbonImmutable::parse($row['confirm_by'])->addMinutes($i)];
    }
    DB::table('appointments')->insert($rows);
}

it('lists what waits for the caller\'s answer: the count, the nearest deadline and the rows by deadline', function () {
    approval_manual();
    $later = approval_waiting(1);
    $this->travel(-30)->minutes();
    $sooner = approval_waiting(0);
    $this->travel(30)->minutes();
    $answered = approval_waiting(2);
    approval_answer($answered, 'approve', $this->manager)->assertOk();
    $nearest = CarbonImmutable::parse(approval_row($sooner)->confirm_by)->utc()->toIso8601ZuluString();
    [, $staff] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);

    foreach ([$this->manager, $staff] as $headers) {
        $data = approval_awaiting($headers)->assertOk()->json('data');

        expect($data['count'])->toBe(2)->and($data['nearest_confirm_by'])->toBe($nearest)
            ->and(array_column($data['appointments'], 'id'))->toBe([$sooner, $later])
            ->and($data['appointments'][0]['confirm_by'])->toBe($nearest)
            ->and($data['appointments'][0]['patient']['first_name'])->not->toBe('')
            ->and($data['appointments'][0]['location']['clinic_id'])->toBe($this->clinicId);
    }
});

it('leaves the rows, and with them every patient, unread when only the numbers are asked for', function () {
    approval_manual();
    approval_waiting();
    app('auth')->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $data = approval_awaiting($this->manager, '?rows=0')->assertOk()->json('data');

    DB::disableQueryLog();
    expect($data['count'])->toBe(1)->and($data['nearest_confirm_by'])->not->toBeNull()->and($data)->not->toHaveKey('appointments');
    // The one read of patient_profiles is the caller's own id, to leave their own bookings out.
    $read = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'from "patient_profiles"') && ! str_contains($sql, '"user_id" = ?'));
    expect($read)->toBe([]);
});

it('counts nothing for another clinic, another location, a removed member or a doctor who is no member', function () {
    approval_manual();
    approval_waiting();
    [, , $other] = clinic_with_manager('Other Clinic');
    $otherLocation = (string) Str::uuid7();
    DB::table('clinic_locations')->insert(['id' => $otherLocation, 'clinic_id' => $this->clinicId, 'name' => 'Annex', 'address_line1' => '2 Side St', 'city' => 'Pasig',
        'timezone' => 'Asia/Manila', 'created_at' => now(), 'updated_at' => now()]);
    [, $elsewhere] = clinic_member($this->clinicId, Role::ClinicStaff, $otherLocation);
    [, $removed] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId, 'REMOVED');

    foreach ([$other, $elsewhere, $removed, $this->doctorHeaders] as $headers) {
        approval_awaiting($headers, '?rows=1')->assertOk()->assertJsonPath('data.count', 0)->assertJsonPath('data.nearest_confirm_by', null)->assertJsonPath('data.appointments', []);
    }
});

it('refuses a caller whose role cannot answer bookings, and a bad parameter', function () {
    approval_awaiting($this->headers)->assertForbidden();
    approval_awaiting(session_for(account(Role::FinanceOfficer)))->assertForbidden();
    approval_awaiting(session_for(account(Role::SuperAdmin)))->assertForbidden();
    approval_awaiting([])->assertUnauthorized();
    approval_awaiting($this->manager, '?rows=maybe')->assertStatus(422);
});

it('does not count the bookings of the caller or of people they act for, nor one whose deadline passed', function () {
    approval_manual();
    [$staff, $headers] = clinic_member($this->clinicId, Role::ClinicStaff, $this->locationId);
    $own = approval_waiting();
    // The booking's patient profile now belongs to the staff member.
    DB::table('patient_profiles')->where('user_id', $staff->id)->update(['user_id' => null]);
    DB::table('patient_profiles')->where('id', approval_row($own)->patient_profile_id)->update(['user_id' => $staff->id]);

    approval_awaiting($headers)->assertOk()->assertJsonPath('data.count', 0);
    approval_awaiting($this->manager)->assertOk()->assertJsonPath('data.count', 1);

    $this->travel(25)->hours();
    [, $fresh] = clinic_member($this->clinicId, Role::ClinicManager); // the earlier sessions have ended
    approval_awaiting($fresh)->assertOk()->assertJsonPath('data.count', 0);
});

it('counts no further than 100 and lists the 20 with the nearest deadlines', function () {
    approval_manual();
    $first = approval_waiting();
    approval_copies($first, 120);

    $data = approval_awaiting($this->manager)->assertOk()->json('data');

    expect($data['count'])->toBe(100)->and($data['appointments'])->toHaveCount(20)->and($data['appointments'][0]['id'])->toBe($first)
        ->and(array_column($data['appointments'], 'confirm_by'))->toBe(collect($data['appointments'])->pluck('confirm_by')->sort()->values()->all());
});

it('answers in the same number of queries for one waiting booking as for several', function () {
    approval_manual();
    $first = approval_waiting();
    $queries = function (int $rows): int {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = approval_awaiting(test()->manager)->assertOk()->json('data');
        DB::disableQueryLog();
        expect($data['appointments'])->toHaveCount($rows);

        return count(DB::getQueryLog());
    };
    $queries(1); // warms the permission cache
    $one = $queries(1);
    approval_copies($first, 5);

    expect($queries(6))->toBe($one);
});

it('has its own rate limit, apart from that of the other appointment reads', function () {
    config(['appointments.limits.awaiting_per_minute' => 2, 'appointments.limits.read_per_minute' => 1]);

    approval_awaiting($this->manager)->assertOk();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/appointments?as=clinic&clinic_id='.$this->clinicId, $this->manager)->assertOk();
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/appointments?as=clinic&clinic_id='.$this->clinicId, $this->manager)->assertStatus(429);
    approval_awaiting($this->manager)->assertOk();
    approval_awaiting($this->manager)->assertStatus(429);
});

/* Review book7 B-2: a booking the clinic approved and then flagged for a change cannot be moved by its patient; the text says what to do. */

it('B-2: says that the clinic must give a new time when an approved booking needs one', function () {
    approval_manual();
    $id = approval_waiting();
    approval_answer($id, 'approve', $this->manager)->assertOk();
    approval_leave();
    expect((bool) approval_row($id)->needs_rescheduling)->toBeTrue();

    // The next Monday: the doctor is away on the day of the booking.
    $later = DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')
        ->where('doctor_service_mode_id', approval_row($id)->doctor_service_mode_id)->orderBy('starts_at')->value('id');

    approval_move($id, approval_hold($this->headers, $later), $this->headers)->assertStatus(409)
        ->assertJsonPath('reason_code', 'reschedule_needs_approval')
        ->assertJsonPath('message', 'This time no longer works. The clinic must give you a new time, or you can cancel and book again.');

    expect(approval_show($id, $this->headers)->json('data.allowed_actions'))->toContain('cancel')->not->toContain('reschedule');
});

it('says nothing of approval on a booking made without accepted terms (web18b)', function () {
    approval_switch();
    $id = approval_book($this->headers, approval_hold($this->headers, $this->freeSlots[0]))->assertCreated()->assertJsonMissingPath('data.approval_mode')->json('data.id');

    approval_show($id, $this->headers)->assertOk()->assertJsonMissingPath('data.approval_mode');
    approval_manual();
    approval_show(approval_waiting(1), $this->headers)->assertOk()->assertJsonPath('data.approval_mode', 'MANUAL');
});

/** A clinic's own row for its location or for one service mode, in force. */
function approval_rule(array $values, ?string $modeId = null): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => $modeId === null ? 'CLINIC_LOCATION' : 'SERVICE_MODE',
        'scope_id' => $modeId ?? test()->locationId, 'effective_from' => '2027-01-01 00:00:00+00', ...$values]);
}

it('refuses a client that shows no terms where the clinic has a booking rule of its own, and books nothing', function (array $rule) {
    approval_switch();
    approval_rule($rule);
    $hold = approval_hold($this->headers, $this->freeSlots[0]);

    approval_book($this->headers, $hold)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION')->assertJsonPath('reason_code', 'update_required')
        ->assertJsonPath('message', 'Please update the app to book at this clinic.');

    expect(DB::table('appointments')->count())->toBe(0)
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->first(['status', 'appointment_id']))->toEqual((object) ['status' => 'ACTIVE', 'appointment_id' => null]);
    // The same hold books once the terms are sent.
    approval_book($this->headers, $hold, approval_terms($this->headers, $hold)->assertOk()->json('data.terms_hash'))->assertCreated();
})->with([
    'approval' => [['approval_mode' => 'AUTO']],
    'pay at clinic' => [['pay_at_clinic' => false]],
    'cancellation' => [['cancellation_rule' => 'FREE']],
    'reservation fee' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true]],
    'follow-up' => [['followup_rule' => 'WAIVED', 'followup_applies_to' => 'FOLLOW_UP_SERVICES', 'followup_scope' => 'DOCTOR']],
]);

it('refuses it also for a rule of the one service mode, and leaves other modes as before', function () {
    approval_switch();
    $mode = (string) DB::table('doctor_availability_slots')->where('id', $this->freeSlots[0])->value('doctor_service_mode_id');
    approval_rule(['approval_mode' => 'MANUAL'], $mode);

    approval_book($this->headers, approval_hold($this->headers, $this->freeSlots[0]))->assertStatus(409)->assertJsonPath('reason_code', 'update_required');
    approval_book($this->headers, approval_hold($this->headers, $this->slots[0]))->assertCreated()->assertJsonPath('data.status', 'PENDING_PAYMENT');
});

it('books as before without terms where the clinic set nothing of the kind, or the switch is off', function (bool $on, array $rule) {
    approval_switch($on);
    approval_rule($rule);

    approval_book($this->headers, approval_hold($this->headers, $this->freeSlots[0]))->assertCreated()->assertJsonPath('data.status', 'CONFIRMED');
})->with([
    'only the accepted desk methods' => [true, ['desk_methods' => '{CASH}']],
    'the switch off' => [false, ['approval_mode' => 'MANUAL']],
]);
