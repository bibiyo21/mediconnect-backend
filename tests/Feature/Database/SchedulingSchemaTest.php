<?php

use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Patients\Models\PatientProfile;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Increment 4.1: the scheduling and appointment tables enforce the booking
 * guarantees themselves (CLAUDE.md §7.5, architecture.md §8.3 layers 4 and 5).
 * Raw inserts on purpose: these must hold even if every service-layer check
 * has a bug.
 */

/** Runs $write in a savepoint and returns the SQLSTATE it failed with (null when it succeeded). */
function db_rejects(callable $write): ?string
{
    try {
        DB::transaction($write);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

beforeEach(function () {
    seed_roles();
    $this->seed(SpecialtySeeder::class);
    $this->location = directory_clinic();
    $this->doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $this->location);
    $this->user = (string) $this->doctor->user_id;
    $this->patient = (string) PatientProfile::where('user_id', $this->user)->value('id');
    $services = DoctorService::where('doctor_profile_id', $this->doctor->id)->get();

    $mode = function (?string $location, string $type, string $serviceId, string $mode = 'APPOINTMENT'): string {
        $id = (string) Str::uuid7();
        DB::table('doctor_service_modes')->insert(['id' => $id, 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $location, 'doctor_service_id' => $serviceId, 'consultation_type' => $type, 'service_mode' => $mode, 'effective_from' => '2026-11-01']);

        return $id;
    };
    $this->inPersonService = (string) $services->firstWhere('consultation_type.value', 'IN_PERSON')?->id;
    $this->onlineService = (string) $services->firstWhere('consultation_type.value', 'ONLINE')?->id;
    $this->inPersonMode = $mode($this->location->id, 'IN_PERSON', $this->inPersonService, 'BOTH');
    $this->onlineMode = $mode(null, 'ONLINE', $this->onlineService);
    $this->mode = $mode;

    $this->slot = function (string $modeId, ?string $location, string $start, string $end): string {
        $id = (string) Str::uuid7();
        DB::table('doctor_availability_slots')->insert(['id' => $id, 'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $location, 'doctor_service_mode_id' => $modeId, 'slot_kind' => 'APPOINTMENT', 'starts_at' => $start, 'ends_at' => $end, 'local_date' => substr($start, 0, 10), 'generation' => 1]);

        return $id;
    };
    $this->hold = fn (string $slotId, string $start, string $end, string $status = 'ACTIVE') => DB::table('appointment_slot_reservations')->insert([
        'id' => (string) Str::uuid7(), 'doctor_availability_slot_id' => $slotId, 'doctor_profile_id' => $this->doctor->id, 'starts_at' => $start, 'ends_at' => $end,
        'patient_profile_id' => $this->patient, 'booked_by_user_id' => $this->user, 'status' => $status, 'expires_at' => now()->addMinutes(10),
    ]);
    $this->appointment = fn (?string $location, string $type, string $start, string $end, string $status = 'CONFIRMED', array $extra = []) => DB::table('appointments')->insert([
        'id' => (string) Str::uuid7(), 'reference_code' => strtoupper(Str::random(8)), 'patient_profile_id' => $this->patient, 'booked_by_user_id' => $this->user,
        'doctor_profile_id' => $this->doctor->id, 'clinic_location_id' => $location, 'doctor_service_id' => $type === 'ONLINE' ? $this->onlineService : $this->inPersonService,
        'doctor_service_mode_id' => $type === 'ONLINE' ? $this->onlineMode : $this->inPersonMode, 'consultation_type' => $type, 'starts_at' => $start, 'ends_at' => $end,
        'timezone' => 'Asia/Manila', 'status' => $status, 'payer_type' => 'SELF_PAY', 'fee_amount' => 65000, ...$extra,
    ]);
});

it('allows only one active hold per slot; a finished hold frees it', function () {
    $slot = ($this->slot)($this->inPersonMode, $this->location->id, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00');
    ($this->hold)($slot, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00');

    expect(db_rejects(fn () => ($this->hold)($slot, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00')))->toBe('23505'); // unique index

    DB::table('appointment_slot_reservations')->update(['status' => 'EXPIRED']);
    expect(db_rejects(fn () => ($this->hold)($slot, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00')))->toBeNull();
});

it('rejects overlapping active holds on two different slots of one doctor (scenario 11 at the database layer)', function () {
    $inPerson = ($this->slot)($this->inPersonMode, $this->location->id, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00');
    $online = ($this->slot)($this->onlineMode, null, '2026-12-01 01:10:00+00', '2026-12-01 01:25:00+00');
    ($this->hold)($inPerson, '2026-12-01 01:00:00+00', '2026-12-01 01:20:00+00');

    expect(db_rejects(fn () => ($this->hold)($online, '2026-12-01 01:10:00+00', '2026-12-01 01:25:00+00')))->toBe('23P01'); // exclusion constraint

    // Back to back is not an overlap: ranges are [start, end).
    $next = ($this->slot)($this->onlineMode, null, '2026-12-01 01:20:00+00', '2026-12-01 01:35:00+00');
    expect(db_rejects(fn () => ($this->hold)($next, '2026-12-01 01:20:00+00', '2026-12-01 01:35:00+00')))->toBeNull();
});

it('rejects overlapping live appointments across a location and online, but not cancelled ones', function () {
    ($this->appointment)($this->location->id, 'IN_PERSON', '2026-12-02 01:00:00+00', '2026-12-02 01:20:00+00');

    expect(db_rejects(fn () => ($this->appointment)(null, 'ONLINE', '2026-12-02 01:10:00+00', '2026-12-02 01:25:00+00')))->toBe('23P01')
        ->and(db_rejects(fn () => ($this->appointment)(null, 'ONLINE', '2026-12-02 01:10:00+00', '2026-12-02 01:25:00+00', 'CANCELLED')))->toBeNull()
        ->and(db_rejects(fn () => ($this->appointment)(null, 'ONLINE', '2026-12-02 01:20:00+00', '2026-12-02 01:35:00+00')))->toBeNull();
});

it('keeps appointment status history append-only', function () {
    ($this->appointment)($this->location->id, 'IN_PERSON', '2026-12-03 01:00:00+00', '2026-12-03 01:20:00+00');
    $appointment = (string) DB::table('appointments')->value('id');
    DB::table('appointment_status_history')->insert(['appointment_id' => $appointment, 'to_status' => 'CONFIRMED', 'actor_type' => 'SYSTEM']);

    expect(db_rejects(fn () => DB::table('appointment_status_history')->update(['to_status' => 'CANCELLED'])))->not->toBeNull()
        ->and(db_rejects(fn () => DB::table('appointment_status_history')->delete()))->not->toBeNull()
        ->and(DB::table('appointment_status_history')->value('to_status'))->toBe('CONFIRMED');
});

it('enforces service mode rules: online has no location and is appointment-only', function () {
    expect(db_rejects(fn () => ($this->mode)($this->location->id, 'ONLINE', $this->onlineService)))->toBe('23514')
        ->and(db_rejects(fn () => ($this->mode)(null, 'ONLINE', $this->onlineService, 'WALK_IN')))->toBe('23514')
        ->and(db_rejects(fn () => ($this->mode)(null, 'IN_PERSON', $this->inPersonService)))->toBe('23514');
});

it('rejects overlapping shifts in one schedule on the same weekday', function () {
    $schedule = (string) Str::uuid7();
    DB::table('doctor_schedules')->insert(['id' => $schedule, 'doctor_profile_id' => $this->doctor->id, 'name' => 'Makati weekdays', 'effective_from' => '2026-12-01', 'created_by' => $this->user]);
    $shift = fn (int $day, string $from, string $to) => DB::table('doctor_schedule_shifts')->insert([
        'id' => (string) Str::uuid7(), 'doctor_schedule_id' => $schedule, 'day_of_week' => $day, 'clinic_location_id' => $this->location->id, 'doctor_service_mode_id' => $this->inPersonMode,
        'starts_at_local' => $from, 'ends_at_local' => $to, 'timezone' => 'Asia/Manila', 'slot_duration_minutes' => 20,
    ]);
    $shift(1, '09:00', '12:00');

    expect(db_rejects(fn () => $shift(1, '11:00', '14:00')))->toBe('23P01')
        ->and(db_rejects(fn () => $shift(1, '12:00', '15:00')))->toBeNull()
        ->and(db_rejects(fn () => $shift(2, '11:00', '14:00')))->toBeNull()
        ->and(db_rejects(fn () => $shift(3, '14:00', '13:00')))->toBe('23514');
});

it('lets only special hours add time (D-11)', function () {
    $exception = fn (string $type, string $effect) => DB::table('doctor_schedule_exceptions')->insert([
        'id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'exception_type' => $type, 'effect' => $effect, 'priority' => 2,
        'doctor_service_mode_id' => $effect === 'ADD_HOURS' ? $this->inPersonMode : null, // 4.4: added hours name their service
        'starts_at' => '2026-12-24 00:00:00+00', 'ends_at' => '2026-12-26 00:00:00+00', 'requested_by' => $this->user,
    ]);

    expect(db_rejects(fn () => $exception('SPECIAL_HOURS', 'BLOCK')))->toBe('23514')
        ->and(db_rejects(fn () => $exception('VACATION', 'ADD_HOURS')))->toBe('23514')
        ->and(db_rejects(fn () => $exception('VACATION', 'BLOCK')))->toBeNull()
        ->and(db_rejects(fn () => $exception('SPECIAL_HOURS', 'ADD_HOURS')))->toBeNull()
        // Blocking never names a service; adding hours always does.
        ->and(db_rejects(fn () => DB::table('doctor_schedule_exceptions')->insert(['id' => (string) Str::uuid7(), 'doctor_profile_id' => $this->doctor->id, 'exception_type' => 'SPECIAL_HOURS', 'effect' => 'ADD_HOURS', 'priority' => 4, 'starts_at' => '2026-12-27 00:00:00+00', 'ends_at' => '2026-12-28 00:00:00+00', 'requested_by' => $this->user])))->toBe('23514');
});

it('keeps policy scope consistent and leaves undecided values empty', function () {
    $policy = fn (string $scope, ?string $id) => DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => $scope, 'scope_id' => $id, 'reservation_hold_minutes' => 10, 'effective_from' => now()]);

    expect(db_rejects(fn () => $policy('PLATFORM', (string) Str::uuid7())))->toBe('23514')
        ->and(db_rejects(fn () => $policy('DOCTOR', null)))->toBe('23514')
        ->and(db_rejects(fn () => $policy('PLATFORM', null)))->toBeNull()
        ->and(DB::table('scheduling_policies')->value('free_cancellation_hours'))->toBeNull(); // D-22 not decided
});

it('requires a membership for HMO appointments and a location for in-person ones', function () {
    expect(db_rejects(fn () => ($this->appointment)($this->location->id, 'IN_PERSON', '2026-12-04 01:00:00+00', '2026-12-04 01:20:00+00', 'CONFIRMED', ['payer_type' => 'HMO'])))->toBe('23514')
        ->and(db_rejects(fn () => ($this->appointment)(null, 'IN_PERSON', '2026-12-04 02:00:00+00', '2026-12-04 02:20:00+00')))->toBe('23514');
});

/** A clinic location policy row with the given values, straight into the table. */
function policy_row(array $values): void
{
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => (string) Str::uuid7(), 'effective_from' => '2026-01-01 00:00:00+00', ...$values]);
}

it('accepts complete booking settings', function (array $values) {
    expect(db_rejects(fn () => policy_row($values)))->toBeNull();
})->with([
    'none set' => [[]],
    'no fee' => [['reservation_fee_type' => 'NONE', 'approval_mode' => 'AUTO', 'pay_at_clinic' => true, 'desk_methods' => '{CASH,CARD,BANK_TRANSFER,OTHER}']],
    'fixed fee' => [['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 1, 'reservation_fee_deductible' => false]],
    'whole price as a percentage' => [['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 10000, 'reservation_fee_deductible' => true]],
    'deadline with hours' => [['cancellation_rule' => 'DEADLINE', 'free_cancellation_hours' => 0]],
    'standard follow-up' => [['followup_rule' => 'STANDARD']],
    'waived follow-up, any earlier visit' => [['followup_rule' => 'WAIVED', 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'DOCTOR']],
    'reduced follow-up' => [['followup_rule' => 'REDUCED', 'followup_basis_points' => 1, 'followup_applies_to' => 'FOLLOW_UP_SERVICES', 'followup_scope' => 'CLINIC', 'followup_window_days' => 3650]],
]);

it('rejects booking settings that are incomplete or contradict themselves', function (array $values) {
    expect(db_rejects(fn () => policy_row($values)))->toBe('23514');
})->with(function () {
    $fixed = ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => 20000, 'reservation_fee_deductible' => true];
    $percent = ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => 2000, 'reservation_fee_deductible' => true];
    $reduced = ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000, 'followup_applies_to' => 'ANY_SERVICE', 'followup_scope' => 'CLINIC'];

    return [
        'unknown approval mode' => [['approval_mode' => 'SOMETIMES']],
        'unknown fee type' => [['reservation_fee_type' => 'HALF']],
        'fixed without amount' => [[...$fixed, 'reservation_fee_amount' => null]],
        'fixed of nothing' => [[...$fixed, 'reservation_fee_amount' => 0]],
        'fixed below zero' => [[...$fixed, 'reservation_fee_amount' => -1]],
        'fixed with a percentage' => [[...$fixed, 'reservation_fee_basis_points' => 1000]],
        'fixed without deductibility' => [[...$fixed, 'reservation_fee_deductible' => null]],
        'percentage without basis points' => [[...$percent, 'reservation_fee_basis_points' => null]],
        'percentage of zero' => [[...$percent, 'reservation_fee_basis_points' => 0]],
        'percentage above the price' => [[...$percent, 'reservation_fee_basis_points' => 10001]],
        'percentage with an amount' => [[...$percent, 'reservation_fee_amount' => 100]],
        'percentage without deductibility' => [[...$percent, 'reservation_fee_deductible' => null]],
        'no fee with an amount' => [['reservation_fee_type' => 'NONE', 'reservation_fee_amount' => 100]],
        'amount without a type' => [['reservation_fee_amount' => 100]],
        'basis points without a type' => [['reservation_fee_basis_points' => 100]],
        'deductibility without a type' => [['reservation_fee_deductible' => true]],
        'no desk method at all' => [['desk_methods' => '{}']],
        'unknown desk method' => [['desk_methods' => '{CASH,CRYPTO}']],
        'empty desk method' => [['desk_methods' => '{NULL}']],
        'unknown cancellation rule' => [['cancellation_rule' => 'NEVER']],
        'deadline without hours' => [['cancellation_rule' => 'DEADLINE']],
        'unknown follow-up rule' => [['followup_rule' => 'FREE']],
        'reduced without basis points' => [[...$reduced, 'followup_basis_points' => null]],
        'reduced by too much' => [[...$reduced, 'followup_basis_points' => 10001]],
        'reduced without the visits it applies to' => [[...$reduced, 'followup_applies_to' => null]],
        'reduced without where the earlier visit counts' => [[...$reduced, 'followup_scope' => null]],
        'waived with basis points' => [[...$reduced, 'followup_rule' => 'WAIVED']],
        'standard with a period' => [['followup_rule' => 'STANDARD', 'followup_window_days' => 30]],
        'a period without a rule' => [['followup_window_days' => 30]],
        'a period of zero days' => [[...$reduced, 'followup_window_days' => 0]],
        'unknown visits' => [[...$reduced, 'followup_applies_to' => 'EVERY']],
        'unknown earlier-visit place' => [[...$reduced, 'followup_scope' => 'CITY']],
    ];
});
