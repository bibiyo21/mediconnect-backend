<?php

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Jobs\ExpireUnansweredBookings;
use App\Modules\Scheduling\Contracts\BookableSlots;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Time to answer (owner, HAG-169; docs/decisions/booking-fees-design.md): a clinic that approves by hand gets at least 60 minutes while it
 * is open. The deadline moves later for that, never past the start less the booking notice; a time that cannot give it is neither booked
 * nor offered. "Open" is the location's opening hours in its own time zone, less holidays and closures.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila')); // a Wednesday
    seed_roles();
    fake_messages();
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
    $shift = fn (string $mode, string $from, string $to) => ['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => $from, 'ends_at' => $to, 'slot_duration_minutes' => 60, 'buffer_minutes' => 0];
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [$shift($paid, '09:00', '12:00'), $shift($free, '13:00', '15:00')]], $this->doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    // By local start: '09:00', '10:00', '11:00' are priced, '13:00' and '14:00' free.
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->get(['id', 'starts_at'])
        ->mapWithKeys(fn ($s) => [CarbonImmutable::parse($s->starts_at)->setTimezone('Asia/Manila')->format('H:i') => $s->id])->all();
    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'CLINIC_LOCATION', 'scope_id' => $this->locationId,
        'effective_from' => '2027-01-01 00:00:00+00', 'approval_mode' => 'MANUAL']);
});

function at_time(string $local): void
{
    test()->travelTo(CarbonImmutable::parse($local, 'Asia/Manila'));
    test()->headers = session_for(test()->patient);
}

function at_hold(string $time): string
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/availability/holds', ['slot_id' => test()->slots[$time]], [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->json('data.reservation_id');
}

function at_terms(string $hold): TestResponse
{
    app('auth')->forgetGuards();

    return test()->getJson("/api/v1/availability/holds/{$hold}/terms", test()->headers);
}

/** Books the time to be paid at the clinic (nothing online), so it waits at once; returns the deadline in clinic time. */
function at_deadline(string $time): string
{
    $hold = at_hold($time);
    $hash = at_terms($hold)->assertOk()->json('data.terms_hash');
    app('auth')->forgetGuards();
    $choice = in_array($time, ['13:00', '14:00'], true) ? [] : ['payment_choice' => 'CLINIC'];
    $data = test()->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY', 'accepted_terms' => $hash, ...$choice],
        [...test()->headers, 'Idempotency-Key' => (string) Str::uuid7()])->assertCreated()->assertJsonPath('data.status', 'PENDING_CONFIRMATION')->json('data');

    return CarbonImmutable::parse($data['confirm_by'])->setTimezone('Asia/Manila')->format('D H:i');
}

function at_refused(string $time): void
{
    $hold = at_hold($time);
    at_terms($hold)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
}

/** @return list<string> the local start times the public list offers on the Monday */
function at_offered(): array
{
    Cache::flush();
    app('auth')->forgetGuards();
    $rows = test()->getJson('/api/v1/doctors/'.test()->doctor->id.'/availability?from=2027-03-08&to=2027-03-08')->assertOk()->json('data');

    return array_map(fn ($s) => CarbonImmutable::parse($s['starts_at'])->setTimezone('Asia/Manila')->format('H:i'), $rows);
}

function at_holiday(array $values): void
{
    DB::table('clinic_holidays')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => test()->clinicId, 'clinic_location_id' => null, 'date' => '2027-03-08', 'name' => 'Synthetic holiday', 'is_closed' => true, ...$values]);
}

it('books and offers on Sunday evening only the times that leave the clinic an open hour (the design example)', function () {
    at_time('2027-03-07 18:00'); // Sunday; the clinic opens Monday 08:00

    expect(at_offered())->toBe(['10:00', '11:00', '13:00', '14:00']);
    at_refused('09:00');
    expect(at_deadline('10:00'))->toBe('Mon 09:00');
});

it('counts only open time: the deadline moves past the confirmation hours until the clinic has been open an hour', function () {
    at_time('2027-03-06 16:30'); // Saturday, half an hour before closing; Sunday is closed

    // 24 hours would end on Sunday 16:30 with half an open hour; the other half is Monday 08:00 to 08:30.
    expect(at_deadline('10:00'))->toBe('Mon 08:30');
    // A free visit later in the day keeps to the same rule.
    expect(at_deadline('13:00'))->toBe('Mon 08:30');
    at_refused('09:00');
});

it('keeps the confirmation hours where the clinic is open long enough within them', function () {
    expect(at_deadline('10:00'))->toBe('Thu 10:00');
});

it('counts a closed holiday and special hours as they are', function (array $holiday, array $offered) {
    at_holiday($holiday);
    at_time('2027-03-07 18:00');
    // Holidays remove the slots from the schedule too; the list here is read from the projection, which is not rebuilt.
    expect(at_offered())->toBe($offered);
})->with([
    'closed for the whole clinic' => [[], []],
    'opening late' => [['is_closed' => false, 'special_opens_at' => '11:00', 'special_closes_at' => '17:00'], ['13:00', '14:00']],
]);

it('gives an unanswered request its full hour before it expires', function () {
    at_time('2027-03-07 18:00');
    at_deadline('10:00');
    at_time('2027-03-08 08:59');
    app()->call([new ExpireUnansweredBookings, 'handle']);
    expect(DB::table('appointments')->value('status'))->toBe('PENDING_CONFIRMATION');
    at_time('2027-03-08 09:00');
    app()->call([new ExpireUnansweredBookings, 'handle']);
    expect(DB::table('appointments')->value('status'))->toBe('EXPIRED');
});

it('leaves the offered times alone where the clinic confirms by itself or the switch is off', function (string $case) {
    $case === 'switch off' ? app(Settings::class)->set('booking.clinic_settings_enabled', false)
        : DB::table('scheduling_policies')->where('scope_id', $this->locationId)->update(['approval_mode' => 'AUTO']);
    at_time('2027-03-07 18:00');

    expect(at_offered())->toBe(['09:00', '10:00', '11:00', '13:00', '14:00']);
})->with(['switch off', 'automatic']);

it('keeps the open hour for an online visit too, every hour counting as open', function () {
    $service = $this->postJson('/api/v1/doctors/me/services', ['consultation_type' => 'ONLINE', 'name' => 'Teleconsultation', 'duration_minutes' => 20, 'fee_amount' => 0], $this->doctorHeaders)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    $this->postJson('/api/v1/schedules', ['name' => 'Online', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 2, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 60, 'buffer_minutes' => 0]]], $this->doctorHeaders)->assertCreated();
    DB::table('scheduling_policies')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'SERVICE_MODE', 'scope_id' => $mode, 'effective_from' => '2027-01-01 00:00:00+00', 'approval_mode' => 'MANUAL']);
    // 09:00 is 119 minutes away: with an hour of notice the clinic would have 59.
    at_time('2027-03-09 07:01');
    Cache::flush();
    app('auth')->forgetGuards();

    $rows = $this->getJson('/api/v1/doctors/'.$this->doctor->id.'/availability?from=2027-03-09&to=2027-03-09')->assertOk()->json('data');

    expect(array_column($rows, 'starts_at'))->toBe(['2027-03-09T02:00:00Z', '2027-03-09T03:00:00Z']);
});

it('asks no more queries for the offered times of many slots than of one', function () {
    $count = function (): int {
        Cache::flush();
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->getJson('/api/v1/doctors/'.test()->doctor->id.'/availability?from=2027-03-08&to=2027-03-08')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // Sunday evening, so the open hour has to be looked for on another day.
    at_time('2027-03-07 18:00');
    $many = $count();
    DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->whereNotIn('id', [$this->slots['10:00'], $this->slots['13:00']])->delete();

    expect($count())->toBe($many);
});

/* The count of open time itself, also at a location with no opening hours entered. */

function at_opened(string $from, string $until, string $locationId): ?string
{
    $deadline = app(BookableSlots::class)->answerDeadline(test()->doctor->id, $locationId, CarbonImmutable::parse($from, 'Asia/Manila'), CarbonImmutable::parse($until, 'Asia/Manila'), 0, 0);

    return $deadline?->setTimezone('Asia/Manila')->format('D H:i');
}

it('counts every hour as open at a location with no opening hours, less its holidays', function () {
    DB::table('clinic_operating_hours')->where('clinic_location_id', $this->locationId)->delete();

    expect(at_opened('2027-03-07 23:30', '2027-03-09 00:00', $this->locationId))->toBe('Mon 00:30')
        ->and(at_opened('2027-03-07 23:30', '2027-03-08 00:29', $this->locationId))->toBeNull();
    at_holiday([]);
    expect(at_opened('2027-03-07 23:30', '2027-03-10 00:00', $this->locationId))->toBe('Tue 00:30');
});

it('takes the holiday of the location before the one of the whole clinic, and none of another clinic', function () {
    at_holiday([]);
    at_holiday(['clinic_location_id' => $this->locationId, 'is_closed' => false, 'special_opens_at' => '12:00', 'special_closes_at' => '13:00']);
    [$otherClinic] = clinic_with_manager();
    at_holiday(['clinic_id' => $otherClinic, 'date' => '2027-03-09']);

    expect(at_opened('2027-03-07 18:00', '2027-03-10 00:00', $this->locationId))->toBe('Mon 13:00')
        ->and(at_opened('2027-03-08 12:30', '2027-03-10 00:00', $this->locationId))->toBe('Tue 08:30');
});

it('does not let online extra hours open a clinic on a holiday entered for every place (review book13b B-1)', function () {
    $service = $this->postJson('/api/v1/doctors/me/services', ['consultation_type' => 'ONLINE', 'name' => 'Teleconsultation', 'duration_minutes' => 20, 'fee_amount' => 0], $this->doctorHeaders)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $this->doctorHeaders)->assertOk()->json('data.service_mode_id');
    foreach ([['exception_type' => 'PUBLIC_HOLIDAY', 'starts_at' => '2027-03-06T00:00:00+08:00', 'ends_at' => '2027-03-06T23:59:00+08:00'],
        ['exception_type' => 'SPECIAL_HOURS', 'doctor_service_mode_id' => $mode, 'starts_at' => '2027-03-06T09:00:00+08:00', 'ends_at' => '2027-03-06T12:00:00+08:00']] as $exception) {
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/schedule-exceptions', $exception, $this->doctorHeaders)->assertCreated();
    }

    // Friday 18:00, after closing: the clinic is next open on Monday at 08:00.
    expect(at_opened('2027-03-05 18:00', '2027-03-09 00:00', $this->locationId))->toBe('Mon 09:00');
});
