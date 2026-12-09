<?php

use App\Modules\Appointments\Contracts\CheckOutAppointments;
use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Exceptions\AppointmentBusy;
use App\Modules\Appointments\Exceptions\InvalidAppointmentTransition;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\AppointmentRescheduling;
use App\Modules\Appointments\Services\RescheduleProposals;
use App\Modules\Appointments\Services\UndoneChanges;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Scheduling\Services\AvailabilityProjector;
use App\Modules\Scheduling\Services\ScheduleExceptions;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Booking races (CLAUDE.md §28.4, increment 6.1) on real parallel database sessions with committed data: a double booking, a retried
 * booking, and a cancel against hold expiry.
 */

beforeEach(function () {
    config(['database.connections.pgsql_second' => config('database.connections.pgsql'), 'appointments.lock_timeout_ms' => 1500]);
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);

    $this->location = directory_clinic();
    $this->doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $this->location);
    $service = DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->where('consultation_type', 'IN_PERSON')->value('id');
    $mode = (string) Str::uuid7();
    DB::table('doctor_service_modes')->insert(['id' => $mode, 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $this->location->id, 'doctor_service_id' => $service, 'consultation_type' => 'IN_PERSON', 'service_mode' => 'APPOINTMENT', 'effective_from' => '2026-01-01']);
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $this->doctor->id, 'name' => 'Mondays', 'effective_from' => '2026-01-01', 'status' => 'ACTIVE', 'created_by' => $this->doctor->user_id]);
    DB::table('doctor_schedule_shifts')->insert(['id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => 1, 'clinic_location_id' => $this->location->id, 'doctor_service_mode_id' => $mode, 'starts_at_local' => '09:00', 'ends_at_local' => '12:00', 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]);
    $monday = CarbonImmutable::now('Asia/Manila')->addDays(2)->next(CarbonImmutable::MONDAY)->toDateString();
    app(AvailabilityProjector::class)->refresh($this->doctor->id);

    $this->slot = DB::table('doctor_availability_slots')->where('local_date', $monday)->orderBy('starts_at')->first();
    $this->userA = patient_account();
    $this->patientA = (string) PatientProfile::query()->where('user_id', $this->userA->id)->value('id');
    $this->hold = app(SlotHolds::class)->hold($this->slot->id, $this->patientA, $this->userA)['id'];
});

afterEach(fn () => fresh_test_database());

it('refuses the booking when another session takes the same time first (appointments_doctor_no_overlap)', function () {
    $other = patient_account();
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    // Session 2 books the same time without touching our hold or slot rows: only the exclusion constraint can refuse.
    $mode = (string) $this->slot->doctor_service_mode_id;
    $second->table('appointments')->insert(['id' => (string) Str::uuid7(), 'reference_code' => 'MCRACE2222', 'patient_profile_id' => PatientProfile::query()->where('user_id', $other->id)->value('id'), 'booked_by_user_id' => $other->id,
        'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $this->location->id, 'doctor_service_id' => DB::table('doctor_service_modes')->where('id', $mode)->value('doctor_service_id'), 'doctor_service_mode_id' => $mode,
        'consultation_type' => 'IN_PERSON', 'starts_at' => $this->slot->starts_at, 'ends_at' => $this->slot->ends_at, 'timezone' => 'Asia/Manila', 'status' => 'CONFIRMED', 'payer_type' => 'SELF_PAY', 'fee_amount' => 0]);

    // Uncommitted: the insert waits on the constraint and gives up (retryable). Committed: it is refused outright.
    expect(fn () => app(AppointmentBooking::class)->book($this->hold, $this->userA))->toThrow(AppointmentBusy::class);
    $second->commit();
    expect(fn () => app(AppointmentBooking::class)->book($this->hold, $this->userA))->toThrow(SlotUnavailable::class)
        ->and(DB::table('appointments')->count())->toBe(1)
        ->and(DB::table('appointment_slot_reservations')->where('id', $this->hold)->value('appointment_id'))->toBeNull();
});

it('books one hold once when two requests arrive together', function () {
    $book = fn () => app(AppointmentBooking::class)->book($this->hold, User::findOrFail($this->userA->id))->id;

    $results = wi_race([$book, $book]);

    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([SlotUnavailable::class, 'ok'])
        ->and(DB::table('appointments')->count())->toBe(1)
        ->and(DB::table('appointment_status_history')->count())->toBe(1);
});

it('answers a booking that waits on a lock as retryable, and the same Idempotency-Key then books', function () {
    $headers = [...signed_in($this->userA), 'Idempotency-Key' => (string) Str::uuid7()];
    $body = ['reservation_id' => $this->hold, 'payer_type' => 'SELF_PAY'];
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('doctor_availability_slots')->where('id', $this->slot->id)->lockForUpdate()->first();
    config(['appointments.lock_timeout_ms' => 300]);

    $this->postJson('/api/v1/appointments', $body, $headers)->assertStatus(409)->assertJsonPath('code', 'CONCURRENT_MODIFICATION');
    $second->rollBack();
    $this->postJson('/api/v1/appointments', $body, $headers)->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
});

it('locks the stale hold before the slot, so a new hold and a cancel of the expired booking never deadlock', function () {
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);
    $other = patient_account();
    $patientB = (string) PatientProfile::query()->where('user_id', $other->id)->value('id');

    $results = wi_race([
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
        fn () => app(SlotHolds::class)->hold($this->slot->id, $patientB, User::findOrFail($other->id))['id'],
    ]);

    $status = DB::table('appointments')->where('id', $id)->value('status');
    expect($status)->toBeIn(['CANCELLED', 'EXPIRED'])
        ->and($results[0]['error'] ?? 'ok')->toBe($status === 'CANCELLED' ? 'ok' : InvalidAppointmentTransition::class)
        ->and($results[1])->toHaveKey('ok');

    // The order itself, which a race cannot show reliably.
    DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->update(['expires_at' => now()->subSecond()]);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'for update') && preg_match('/from "(appointment_slot_reservations|doctor_availability_slots)"/', $query->sql, $m)) {
            $locks[] = $m[1];
        }
    });
    app(SlotHolds::class)->hold($this->slot->id, $this->patientA, $this->userA);
    expect($locks)->toBe(['appointment_slot_reservations', 'doctor_availability_slots']);
});

it('replays a booking with the same Idempotency-Key without a second appointment', function () {
    $headers = [...signed_in($this->userA), 'Idempotency-Key' => (string) Str::uuid7()];
    $body = ['reservation_id' => $this->hold, 'payer_type' => 'SELF_PAY'];

    $first = $this->postJson('/api/v1/appointments', $body, $headers)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/appointments', $body, $headers)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first);
    expect(DB::table('appointments')->count())->toBe(1);
});

it('ends in exactly one final state when a cancel races hold expiry', function () {
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['expires_at' => now()->subSecond()]);

    $results = wi_race([
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
        fn () => app(SlotHolds::class)->expireDue(),
    ]);

    $status = DB::table('appointments')->where('id', $id)->value('status');
    expect($status)->toBeIn(['CANCELLED', 'EXPIRED'])
        ->and($results[1])->toHaveKey('ok') // the job never deadlocks or fails
        ->and($results[0]['error'] ?? 'ok')->toBe($status === 'CANCELLED' ? 'ok' : 'App\\Modules\\Appointments\\Exceptions\\InvalidAppointmentTransition')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->count())->toBe(2)
        ->and(DB::table('appointment_slot_reservations')->where('id', $this->hold)->value('status'))->toBeIn(['RELEASED', 'EXPIRED'])
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slot->id)->value('status'))->toBe('OPEN');
});

it('answers a cancel with a retryable 409 while another session holds the booking lock', function () {
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('appointment_slot_reservations')->where('id', $this->hold)->lockForUpdate()->first();
    config(['appointments.lock_timeout_ms' => 300]);

    // The hold row is locked by the other session: 409 "retry", nothing changed.
    expect(fn () => app(AppointmentActions::class)->cancel($id, $this->userA, CancellationReason::Other))->toThrow(AppointmentBusy::class)
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('PENDING_PAYMENT');
    $second->rollBack();
});

/** A confirmed booking on the first slot and the same patient's hold on the third (increment 6.3). */
function confirmed_with_new_hold(object $t): array
{
    $id = app(AppointmentBooking::class)->book($t->hold, $t->userA)->id;
    DB::table('appointment_slot_reservations')->where('id', $t->hold)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CONFIRMED']);
    $target = DB::table('doctor_availability_slots')->where('local_date', $t->slot->local_date)->orderBy('starts_at')->skip(2)->first();

    return [$id, app(SlotHolds::class)->hold($target->id, $t->patientA, $t->userA)['id'], $target];
}

it('moves an appointment once when the same reschedule arrives twice', function () {
    [$id, $hold, $target] = confirmed_with_new_hold($this);
    $move = fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->id;

    $results = wi_race([$move, $move]);

    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([SlotUnavailable::class, 'ok'])
        ->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1)
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('reason', 'RESCHEDULED')->count())->toBe(1)
        ->and(DB::table('doctor_availability_slots')->whereIn('id', [$this->slot->id, $target->id])->orderBy('starts_at')->pluck('status')->all())->toBe(['OPEN', 'BOOKED']);
});

it('leaves no time booked when a cancel races a reschedule', function () {
    [$id, $hold, $target] = confirmed_with_new_hold($this);

    $results = wi_race([
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
        fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->id,
    ]);

    $moved = DB::table('appointments')->where('id', $id)->value('reschedule_count') === 1;
    expect($results[0])->toHaveKey('ok')
        ->and($results[1]['error'] ?? 'ok')->toBe($moved ? 'ok' : InvalidAppointmentTransition::class)
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CANCELLED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slot->id)->value('status'))->toBe('OPEN')
        // A refused move leaves the patient's new hold, which expires by itself.
        ->and(DB::table('doctor_availability_slots')->where('id', $target->id)->value('status'))->toBe($moved ? 'OPEN' : 'HELD');
});

it('keeps the old time when another session takes the new one first, and answers a lock wait as retryable', function () {
    [$id, $hold, $target] = confirmed_with_new_hold($this);
    $other = patient_account();
    $row = (array) DB::table('appointments')->where('id', $id)->first();
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('appointments')->insert([...$row, 'id' => (string) Str::uuid7(), 'reference_code' => 'MCRACE3333', 'booked_by_user_id' => $other->id,
        'patient_profile_id' => PatientProfile::query()->where('user_id', $other->id)->value('id'), 'doctor_availability_slot_id' => null,
        'starts_at' => $target->starts_at, 'ends_at' => $target->ends_at]);
    $move = fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, $this->userA);

    expect($move)->toThrow(AppointmentBusy::class);
    $second->commit();
    expect($move)->toThrow(SlotUnavailable::class)
        ->and(DB::table('appointments')->where('id', $id)->first(['starts_at', 'reschedule_count']))->toEqual((object) ['starts_at' => $row['starts_at'], 'reschedule_count' => 0])
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('ACTIVE')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slot->id)->value('status'))->toBe('BOOKED');
});

it('never moves onto an expired hold while the expiry job runs', function () {
    [$id, $hold, $target] = confirmed_with_new_hold($this);
    DB::table('appointment_slot_reservations')->where('id', $hold)->update(['expires_at' => now()->subSecond()]);

    $results = wi_race([
        fn () => app(SlotHolds::class)->expireDue(),
        fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->id,
    ]);

    expect($results[0])->toHaveKey('ok')
        ->and($results[1]['error'] ?? 'ok')->toBe(SlotUnavailable::class)
        ->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(0)
        ->and(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('EXPIRED')
        ->and(DB::table('doctor_availability_slots')->whereIn('id', [$this->slot->id, $target->id])->orderBy('starts_at')->pluck('status')->all())->toBe(['BOOKED', 'OPEN']);
});

it('keeps the flag and its task consistent when a doctor check-out races a reschedule', function () {
    [$id, $hold] = confirmed_with_new_hold($this);
    $day = CarbonImmutable::parse($this->slot->local_date, 'Asia/Manila');

    $results = wi_race([
        fn () => DB::transaction(fn () => app(CheckOutAppointments::class)->flagForCheckOut($this->doctor->id, $this->location->id, $day->utc(), $day->endOfDay()->utc()))['flagged'],
        fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->id,
    ]);

    // Either order is fine: flagged after the move (one open task), or moved after the flag (task resolved, flag cleared).
    expect($results[0])->toHaveKey('ok')->and($results[1])->toHaveKey('ok')
        ->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1)
        ->and(DB::table('rescheduling_tasks')->where('appointment_id', $id)->where('status', '<>', 'RESOLVED')->count())
        ->toBe((int) DB::table('appointments')->where('id', $id)->value('needs_rescheduling'));
});

it('earns one refund outcome when a late cancel of a flagged appointment races its move', function () {
    [$id, $hold] = confirmed_with_new_hold($this);
    // A paid booking inside the no-refund window, flagged by the provider; the new time is inside it too.
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true, 'policy_snapshot' => json_encode(['free_cancellation_hours' => 1000])]);

    $results = wi_race([
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
        fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->id,
    ]);

    // Cancel first: the flag earns FULL and the move is refused. Move first: the flag is gone and the new time is judged normally.
    $moved = DB::table('appointments')->where('id', $id)->value('reschedule_count') === 1;
    expect($results[0])->toHaveKey('ok')
        ->and($results[1]['error'] ?? 'ok')->toBe($moved ? 'ok' : InvalidAppointmentTransition::class)
        ->and(DB::table('appointments')->where('id', $id)->value('refund_eligibility'))->toBe($moved ? 'NONE' : 'FULL')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'CANCELLED')->count())->toBe(1);
});

it('does not flag an appointment that left a removed time while availability was being rebuilt', function () {
    [$id] = confirmed_with_new_hold($this);
    DB::table('doctor_schedule_shifts')->update(['starts_at_local' => '10:00']);
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('appointments')->where('id', $id)->update(['doctor_availability_slot_id' => null]);

    $results = wi_race_with_parent(
        [fn () => app(AvailabilityProjector::class)->refresh($this->doctor->id)['flagged']],
        function () use ($second) {
            usleep(1_500_000);
            $second->commit();
        },
    );

    expect($results[0])->toHaveKey('ok')
        ->and((bool) DB::table('appointments')->where('id', $id)->value('needs_rescheduling'))->toBeFalse()
        ->and(DB::table('rescheduling_tasks')->where('appointment_id', $id)->count())->toBe(0);
});

it('does not clear a flag, or send a notice, for an appointment the patient cancelled while the undo waited', function () {
    [$id] = confirmed_with_new_hold($this);
    flag_with_task($id);
    $second = DB::connection('pgsql_second');
    $second->beginTransaction();
    $second->table('appointments')->where('id', $id)->update(['status' => 'CANCELLED']);

    $results = wi_race_with_parent(
        [fn () => app(UndoneChanges::class)->clearFor($this->doctor->id)],
        function () use ($second) {
            usleep(700_000);
            $second->commit();
        },
    );

    expect($results[0]['ok'] ?? $results[0])->toBe(0)
        ->and(DB::table('notifications')->where('type', 'appointments.original_time_stands')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'appointments.rescheduling_flag_cleared')->count())->toBe(0);
});

it('gives one consistent outcome when a late cancel races the undo', function () {
    [$id] = confirmed_with_new_hold($this);
    DB::table('appointments')->where('id', $id)->update(['fee_amount' => 65000, 'policy_snapshot' => json_encode(['free_cancellation_hours' => 1000])]);
    flag_with_task($id);

    $results = wi_race([
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
        fn () => app(UndoneChanges::class)->clearFor($this->doctor->id),
    ]);

    expect($results[0])->toHaveKey('ok')->and($results[1])->toHaveKey('ok');
    $cleared = $results[1]['ok'] === 1;
    expect(DB::table('appointments')->where('id', $id)->value('refund_eligibility'))->toBe($cleared ? 'NONE' : 'FULL')
        ->and(DB::table('notifications')->where('type', 'appointments.original_time_stands')->count() > 0)->toBe($cleared);
});

/** The flag as a writer leaves it: with its open task. The time itself is still offered, so the clearer may clear it. */
function flag_with_task(string $id): void
{
    DB::table('appointments')->where('id', $id)->update(['needs_rescheduling' => true]);
    DB::table('rescheduling_tasks')->insert(['id' => (string) Str::uuid7(), 'appointment_id' => $id, 'reason' => 'SCHEDULE_CHANGE', 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
}

function open_tasks(string $id): int
{
    return DB::table('rescheduling_tasks')->where('appointment_id', $id)->where('status', '<>', 'RESOLVED')->count();
}

it('ends flagged when a new blocking exception races the undo', function () {
    [$id] = confirmed_with_new_hold($this);
    flag_with_task($id);
    $starts = CarbonImmutable::parse((string) $this->slot->starts_at);

    $results = wi_race([
        fn () => count(app(ScheduleExceptions::class)->create($this->doctor->id, ['exception_type' => 'SICK_LEAVE', 'starts_at' => $starts->toIso8601String(), 'ends_at' => $starts->addHour()->toIso8601String()],
            User::findOrFail($this->doctor->user_id))['affected_appointments']),
        fn () => app(UndoneChanges::class)->clearFor($this->doctor->id),
    ]);

    // Whoever locks the row first, the new cause is never lost.
    expect($results[0]['ok'] ?? $results[0])->toBe(1)->and($results[1])->toHaveKey('ok')
        ->and((bool) DB::table('appointments')->where('id', $id)->value('needs_rescheduling'))->toBeTrue()
        ->and(open_tasks($id))->toBe(1);
});

it('ends moved and unflagged when a move or a proposal acceptance races the undo', function (string $way) {
    if ($way === 'move') {
        [$id, $hold] = confirmed_with_new_hold($this);
        $move = fn () => app(AppointmentRescheduling::class)->reschedule($id, $hold, User::findOrFail($this->userA->id))->status;
    } else {
        [$id, $proposal] = proposed_move($this);
        $move = fn () => app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status;
    }
    flag_with_task($id);

    $results = wi_race([$move, fn () => app(UndoneChanges::class)->clearFor($this->doctor->id)]);

    expect($results[0])->toHaveKey('ok')->and($results[1])->toHaveKey('ok')
        ->and((int) DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe(1)
        ->and((bool) DB::table('appointments')->where('id', $id)->value('needs_rescheduling'))->toBeFalse()
        ->and(open_tasks($id))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'appointments.rescheduling_flag_cleared')->count())->toBe($results[1]['ok']);
})->with(['move', 'proposal']);

/** A free CONFIRMED booking on the first Monday time, a proposal for the third one, and the clinic member who made it. */
function proposed_move(object $test): array
{
    DB::table('doctor_services')->where('doctor_profile_id', $test->doctor->id)->update(['fee_amount' => 0]);
    $id = app(AppointmentBooking::class)->book($test->hold, $test->userA)->id;
    $slots = DB::table('doctor_availability_slots')->where('local_date', $test->slot->local_date)->orderBy('starts_at')->get();
    $staff = clinic_member((string) $test->location->clinic_id, Role::ClinicStaff)[0];
    app(RescheduleProposals::class)->propose($id, $slots[2]->id, $staff);

    return [$id, (string) DB::table('appointment_reschedule_proposals')->value('id'), $slots, $staff];
}

function expect_one_consistent_end(string $id): void
{
    $appointment = DB::table('appointments')->where('id', $id)->first();
    $live = $appointment->status === 'CANCELLED' ? [] : [$appointment->doctor_availability_slot_id];
    expect(DB::table('appointment_reschedule_proposals')->where('status', 'PENDING')->count())->toBe(0)
        ->and(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(0)
        ->and(DB::table('doctor_availability_slots')->where('status', '<>', 'OPEN')->pluck('id')->all())->toBe($live);
}

it('ends in one consistent state when acceptance races a cancel', function () {
    [$id, $proposal] = proposed_move($this);

    $results = wi_race([
        fn () => app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status,
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->userA->id), CancellationReason::Other)->status,
    ]);

    // The cancel always lands; the acceptance lands first or is refused. Nobody deadlocks.
    expect($results[1])->toHaveKey('ok')
        ->and($results[0]['error'] ?? 'ok')->toBeIn(['ok', InvalidAppointmentTransition::class])
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CANCELLED');
    expect_one_consistent_end($id);
});

it('moves once when acceptance races the patient\'s own move', function () {
    [$id, $proposal, $slots] = proposed_move($this);
    $own = app(SlotHolds::class)->hold($slots[4]->id, $this->patientA, $this->userA)['id'];

    $results = wi_race([
        fn () => app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status,
        fn () => app(AppointmentRescheduling::class)->reschedule($id, $own, User::findOrFail($this->userA->id))->status,
    ]);

    $accepted = isset($results[0]['ok']);
    expect($results[1])->toHaveKey('ok')
        ->and($results[0]['error'] ?? 'ok')->toBeIn(['ok', InvalidAppointmentTransition::class])
        ->and(DB::table('appointments')->where('id', $id)->value('doctor_availability_slot_id'))->toBe($slots[4]->id)
        ->and(DB::table('appointments')->where('id', $id)->value('reschedule_count'))->toBe($accepted ? 2 : 1)
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe($accepted ? 'ACCEPTED' : 'SUPERSEDED');
    expect_one_consistent_end($id);
});

it('ends in one consistent state when acceptance races check-in', function () {
    [$id, $proposal, , $staff] = proposed_move($this);
    // Same day, before the start: both are still possible.
    $this->travelTo(CarbonImmutable::parse((string) $this->slot->starts_at)->subMinutes(30));

    $results = wi_race([
        fn () => app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status,
        fn () => app(AppointmentActions::class)->checkIn($id, User::findOrFail($staff->id))->status,
    ]);

    $appointment = DB::table('appointments')->where('id', $id)->first();
    expect($results[0]['error'] ?? 'ok')->toBeIn(['ok', InvalidAppointmentTransition::class])
        // Accepted first: the new time is still today, so check-in lands on it. Checked in first: nothing moves.
        ->and($results[1])->toHaveKey('ok')
        ->and($appointment->status)->toBe('CHECKED_IN')
        ->and((int) $appointment->reschedule_count)->toBe(isset($results[0]['ok']) ? 1 : 0);
    expect_one_consistent_end($id);
});

it('either accepts or expires at the expiry instant, never both', function () {
    [$id, $proposal, $slots] = proposed_move($this);
    $expires = CarbonImmutable::parse((string) DB::table('appointment_reschedule_proposals')->value('expires_at'));

    // One clock just before the expiry, one on it.
    $results = wi_race([
        function () use ($id, $proposal, $expires) {
            CarbonImmutable::setTestNow($expires->subSecond());

            return app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status;
        },
        function () use ($expires) {
            CarbonImmutable::setTestNow($expires);

            return app(RescheduleProposals::class)->expireDue();
        },
    ]);

    $accepted = isset($results[0]['ok']);
    expect($results[1])->toHaveKey('ok')
        ->and($results[0]['error'] ?? 'ok')->toBeIn(['ok', InvalidAppointmentTransition::class])
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe($accepted ? 'ACCEPTED' : 'EXPIRED')
        ->and(DB::table('appointments')->where('id', $id)->value('doctor_availability_slot_id'))->toBe($slots[$accepted ? 2 : 0]->id);
    expect_one_consistent_end($id);
});

it('keeps one open proposal when two are made at once', function () {
    DB::table('doctor_services')->where('doctor_profile_id', $this->doctor->id)->update(['fee_amount' => 0]);
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    $slots = DB::table('doctor_availability_slots')->where('local_date', $this->slot->local_date)->orderBy('starts_at')->get();
    $staff = [clinic_member((string) $this->location->clinic_id, Role::ClinicStaff)[0], clinic_member((string) $this->location->clinic_id, Role::ClinicStaff)[0]];

    $results = wi_race([
        fn () => app(RescheduleProposals::class)->propose($id, $slots[2]->id, User::findOrFail($staff[0]->id))->status,
        fn () => app(RescheduleProposals::class)->propose($id, $slots[4]->id, User::findOrFail($staff[1]->id))->status,
    ]);

    expect(array_filter($results, fn (array $r) => isset($r['ok'])))->toHaveCount(1)
        ->and(array_values(array_filter(array_column($results, 'error'))))->toBe([InvalidAppointmentTransition::class])
        ->and(DB::table('appointment_reschedule_proposals')->where('status', 'PENDING')->count())->toBe(1)
        ->and(DB::table('appointment_slot_reservations')->where('status', 'ACTIVE')->count())->toBe(1);
});

it('ends in one consistent state when acceptance races a withdrawal', function () {
    [$id, $proposal, $slots, $staff] = proposed_move($this);

    $results = wi_race([
        fn () => app(RescheduleProposals::class)->accept($id, $proposal, User::findOrFail($this->userA->id))->status,
        fn () => app(RescheduleProposals::class)->withdraw($id, $proposal, User::findOrFail($staff->id))->status,
    ]);

    $accepted = isset($results[0]['ok']);
    expect(isset($results[1]['ok']))->toBe(! $accepted)
        ->and($results[$accepted ? 1 : 0]['error'])->toBe(InvalidAppointmentTransition::class)
        ->and(DB::table('appointment_reschedule_proposals')->value('status'))->toBe($accepted ? 'ACCEPTED' : 'WITHDRAWN')
        ->and(DB::table('appointments')->where('id', $id)->value('doctor_availability_slot_id'))->toBe($slots[$accepted ? 2 : 0]->id);
    expect_one_consistent_end($id);
});

it('completes once when two completions arrive together, and writes one history row and one notice', function () {
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CHECKED_IN']); // FIXTURE: the check-in is covered in BookingTest
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->addMinutes(5)); // completion opens at the start (B-M1); the forks inherit this clock
    $doctorUser = User::findOrFail($this->doctor->user_id);
    app(AssignsRoles::class)->assign($doctorUser, Role::Doctor);
    $complete = fn () => app(AppointmentActions::class)->complete($id, User::findOrFail($this->doctor->user_id))->status;

    $results = wi_race([$complete, $complete]);

    expect(collect(wi_outcomes($results))->sort()->values()->all())->toBe([InvalidAppointmentTransition::class, 'ok'])
        ->and(DB::table('appointments')->where('id', $id)->value('status'))->toBe('COMPLETED')
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->where('to_status', 'COMPLETED')->count())->toBe(1)
        ->and(DB::table('notifications')->where('type', 'appointments.completed')->count())->toBe(1);
});

it('ends in one consistent state when a complete races a cancel by the clinic', function () {
    $id = app(AppointmentBooking::class)->book($this->hold, $this->userA)->id;
    DB::table('appointment_slot_reservations')->where('id', $this->hold)->update(['status' => 'CONVERTED']);
    DB::table('appointments')->where('id', $id)->update(['status' => 'CHECKED_IN']);
    $this->travelTo(CarbonImmutable::parse((string) DB::table('appointments')->where('id', $id)->value('starts_at'))->addMinutes(5)); // so the complete can win too
    app(AssignsRoles::class)->assign(User::findOrFail($this->doctor->user_id), Role::Doctor);

    $results = wi_race([
        fn () => app(AppointmentActions::class)->complete($id, User::findOrFail($this->doctor->user_id))->status,
        fn () => app(AppointmentActions::class)->cancel($id, User::findOrFail($this->doctor->user_id), CancellationReason::DoctorUnavailable)->status,
    ]);

    $status = DB::table('appointments')->where('id', $id)->value('status');
    expect($status)->toBeIn(['COMPLETED', 'CANCELLED'])
        ->and(collect(wi_outcomes($results))->filter(fn ($o) => $o === 'ok')->count())->toBe(1)
        ->and(DB::table('appointment_status_history')->where('appointment_id', $id)->whereIn('to_status', ['COMPLETED', 'CANCELLED'])->count())->toBe(1);
});
