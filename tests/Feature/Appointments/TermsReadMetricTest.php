<?php

use App\Modules\Administration\Contracts\Settings;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/* review book5 A-3: DOUBLE_BOOKING_REJECTIONS counts refused bookings and holds, not a page that reads the terms of a time that is gone. */

it('counts a refused booking of a time that is gone, and not a read of its terms', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    $this->messages = fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    app(Settings::class)->set('booking.clinic_settings_enabled', true);
    [$clinicId, $locationId, $manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$clinicId}/locations/{$locationId}/operating-hours", ['hours' => [['day_of_week' => 1, 'opens_at' => '08:00', 'closes_at' => '17:00']]], $manager)->assertOk();
    app('auth')->forgetGuards();
    [, $doctor] = verified_doctor('0123456', 'ACTIVE');
    assign($clinicId, $locationId, $manager, $doctor);
    $service = $this->postJson('/api/v1/doctors/me/services', in_person($locationId, 65000), $doctor)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $doctor)->assertOk()->json('data.service_mode_id');
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]]], $doctor)->assertCreated();
    app('auth')->forgetGuards();
    $slot = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->value('id');
    $headers = session_for(patient_account());
    $key = fn () => [...$headers, 'Idempotency-Key' => (string) Str::uuid7()];
    $hold = $this->postJson('/api/v1/availability/holds', ['slot_id' => $slot], $key())->assertCreated()->json('data.reservation_id');
    // The clinic takes the time away under the hold.
    DB::table('doctor_schedules')->update(['status' => 'ARCHIVED']);
    $counted = 0;
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$counted) {
        $counted += ($log->context['metric'] ?? null) === 'DOUBLE_BOOKING_REJECTIONS' ? 1 : 0;
    });

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/availability/holds/{$hold}/terms", $headers)->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    $this->getJson("/api/v1/availability/holds/{$hold}/terms", $headers)->assertStatus(409);
    expect($counted)->toBe(0);

    app('auth')->forgetGuards();
    $this->postJson('/api/v1/appointments', ['reservation_id' => $hold, 'payer_type' => 'SELF_PAY'], $key())->assertStatus(409)->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    expect($counted)->toBe(1);
});
