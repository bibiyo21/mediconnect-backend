<?php

use App\Modules\Discovery\Services\DoctorDocuments;
use App\Modules\Hmo\Contracts\ErasesPatientMemberships;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Scheduling\Services\SlotHolds;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Increment 7B-1: HMO booking waits for the clinic's coverage answer and never charges; paying yourself needs explicit consent; the doctor
 * search filter shows verified, in-date acceptance only (D-29). Synthetic organizations and numbers only.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinicId, $this->locationId, $this->manager] = clinic_with_manager();
    $this->putJson("/api/v1/clinics/{$this->clinicId}/locations/{$this->locationId}/operating-hours", ['hours' => array_map(fn ($d) => ['day_of_week' => $d, 'opens_at' => '08:00', 'closes_at' => '17:00'], [1, 2, 3, 4, 5, 6])], $this->manager)->assertOk();
    app('auth')->forgetGuards();
    [$this->doctor, $doctorHeaders] = verified_doctor('0123456', 'ACTIVE');
    assign($this->clinicId, $this->locationId, $this->manager, $doctorHeaders);
    $service = $this->postJson('/api/v1/doctors/me/services', in_person($this->locationId, 65000), $doctorHeaders)->assertCreated()->json('data.id');
    $mode = $this->putJson("/api/v1/doctors/me/services/{$service}/mode", ['service_mode' => 'APPOINTMENT'], $doctorHeaders)->assertOk()->json('data.service_mode_id');
    $this->postJson('/api/v1/schedules', ['name' => 'Mondays', 'effective_from' => '2027-03-03', 'shifts' => [['day_of_week' => 1, 'doctor_service_mode_id' => $mode, 'starts_at' => '09:00', 'ends_at' => '12:00', 'slot_duration_minutes' => 20, 'buffer_minutes' => 5]]], $doctorHeaders)->assertCreated();
    app('auth')->forgetGuards();
    $this->slots = DB::table('doctor_availability_slots')->where('local_date', '2027-03-08')->orderBy('starts_at')->pluck('id')->all();

    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
    $this->profile = (string) PatientProfile::where('user_id', $this->patient->id)->value('id');
    $this->hmo = hmo_org();
    $this->card = hmo_membership($this->profile, $this->hmo);
    $this->reviewer = account(Role::Admin)->id;
    hmo_accept($this->doctor->id, $this->hmo, $this->locationId, $this->reviewer);
    hmo_accredit($this->locationId, $this->hmo, $this->reviewer);
});

function hmo_accept(string $doctorId, string $hmoId, ?string $locationId, string $by, array $extra = []): string
{
    $id = (string) Str::uuid7();
    $status = $extra['verification_status'] ?? 'VERIFIED';
    DB::table('hmo_doctor_acceptance')->insert(['id' => $id, 'doctor_profile_id' => $doctorId, 'hmo_id' => $hmoId, 'clinic_location_id' => $locationId,
        'consultation_type' => $locationId === null ? 'ONLINE' : 'IN_PERSON', 'effective_from' => '2027-01-01', 'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
        ...$extra, 'verification_status' => $status, 'verified_by' => $status === 'VERIFIED' ? $by : null, 'verified_at' => $status === 'VERIFIED' ? now() : null]);

    return $id;
}

function hmo_accredit(string $locationId, string $hmoId, string $by): void
{
    DB::table('hmo_clinic_accreditations')->insert(['id' => (string) Str::uuid7(), 'clinic_location_id' => $locationId, 'hmo_id' => $hmoId,
        'effective_from' => '2027-01-01', 'verification_status' => 'VERIFIED', 'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
}

function hmo_hold(array $headers, string $slotId): string
{
    return hmo_call('POST', 'availability/holds', $headers, ['slot_id' => $slotId])->assertCreated()->json('data.reservation_id');
}

function hmo_book(array $headers, string $slotId, string $card): TestResponse
{
    return hmo_call('POST', 'appointments', $headers, ['reservation_id' => hmo_hold($headers, $slotId), 'payer_type' => 'HMO', 'hmo_membership_id' => $card]);
}

function hmo_decide(array $headers, string $checkId, string $status): TestResponse
{
    return hmo_call('PATCH', "hmos/coverage-checks/{$checkId}", $headers, ['status' => $status]);
}

it('books an HMO visit as PENDING_CONFIRMATION with a 24 hour hold, a PENDING check and nothing to pay', function () {
    $data = hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated()->json('data');

    expect($data['status'])->toBe('PENDING_CONFIRMATION')->and($data['payer_type'])->toBe('HMO')
        ->and($data['hold_expires_at'])->toBe(CarbonImmutable::now()->addDay()->utc()->toIso8601ZuluString());
    $detail = hmo_call('GET', "appointments/{$data['id']}", $this->headers)->assertOk()->json('data');
    expect($detail['coverage']['status'])->toBe('PENDING')->and($detail['allowed_actions'])->not->toContain('pay');
    hmo_call('POST', 'payments', $this->headers, ['payable_type' => 'APPOINTMENT', 'payable_id' => $data['id'], 'method' => 'GCASH'])->assertStatus(409);
    expect(DB::table('payments')->count())->toBe(0);
});

it('refuses a card that is retired, not accepted, not accredited, pending review or somebody else\'s', function () {
    $hold = hmo_hold($this->headers, $this->slots[0]);
    $book = fn (string $card) => hmo_call('POST', 'appointments', $this->headers, ['reservation_id' => $hold, 'payer_type' => 'HMO', 'hmo_membership_id' => $card]);
    [, , $other] = hmo_patient();
    $book(hmo_membership($other, $this->hmo, hash: 'b'))->assertStatus(422);
    $book(hmo_membership($this->profile, hmo_org('Tala Sample Care'), hash: 'c'))->assertStatus(422)->assertJsonPath('reason_code', 'hmo_not_accepted');
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING']);
    $book($this->card)->assertStatus(422)->assertJsonPath('reason_code', 'clinic_not_accredited');
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null]);
    $book($this->card)->assertStatus(422)->assertJsonPath('reason_code', 'hmo_not_accepted');
    DB::table('hmo_memberships')->where('id', $this->card)->update(['retired_at' => now()]);
    $book($this->card)->assertStatus(422)->assertJsonPath('reason_code', 'membership_retired');
    expect(DB::table('appointments')->count())->toBe(0)->and(DB::table('hmo_coverage_checks')->count())->toBe(0);
});

it('confirms on the clinic\'s VERIFIED answer, once, with the card masked', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $check = DB::table('hmo_coverage_checks')->value('id');
    $list = hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $this->manager)->assertOk();
    expect($list->json('data.0.id'))->toBe($check)->and($list->getContent())->not->toContain('cipher');

    hmo_decide($this->manager, $check, 'VERIFIED')->assertOk()->assertJsonPath('data.status', 'VERIFIED');

    expect(DB::table('appointments')->where('id', $id)->value('status'))->toBe('CONFIRMED')
        ->and(DB::table('appointment_slot_reservations')->value('status'))->toBe('CONVERTED');
    hmo_decide($this->manager, $check, 'REJECTED')->assertStatus(409)->assertJsonPath('reason_code', 'coverage_already_decided');
    // No money was taken, so a cancel records nothing to refund.
    hmo_call('POST', "appointments/{$id}/cancel", $this->headers, ['reason' => 'SCHEDULE_CONFLICT'])->assertOk()->assertJsonPath('data.refund_eligibility', null);
});

it('hides checks from anyone without authority at the location, and refuses confirming a removed card', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    $check = DB::table('hmo_coverage_checks')->value('id');
    [, , $elsewhere] = clinic_with_manager('Reyes Clinic');

    hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $elsewhere)->assertForbidden();
    hmo_decide($elsewhere, $check, 'VERIFIED')->assertNotFound();
    hmo_decide($this->headers, $check, 'VERIFIED')->assertForbidden();
    DB::table('hmo_memberships')->where('id', $this->card)->update(['retired_at' => now()]);
    hmo_decide($this->manager, $check, 'VERIFIED')->assertStatus(409)->assertJsonPath('reason_code', 'membership_retired');
    expect(DB::table('appointments')->value('status'))->toBe('PENDING_CONFIRMATION');
});

it('charges nothing when coverage is rejected, and becomes self-pay only with the patient\'s consent to the booked fee', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $check = DB::table('hmo_coverage_checks')->value('id');
    $consent = fn (array $headers, int $fee = 65000, bool $yes = true) => hmo_call('POST', "hmos/coverage-checks/{$check}/self-pay-consent", $headers, ['consent' => $yes, 'accepted_fee_amount' => $fee]);
    $consent($this->headers)->assertStatus(409)->assertJsonPath('reason_code', 'coverage_not_failed');

    hmo_decide($this->manager, $check, 'REJECTED')->assertOk();

    expect(DB::table('appointments')->value('status'))->toBe('PENDING_CONFIRMATION')->and(DB::table('payments')->count())->toBe(0)
        ->and(DB::table('notifications')->where('type', 'appointments.needs_attention')->count())->toBe(1);
    [, $stranger] = hmo_patient();
    $consent($stranger)->assertNotFound();
    $consent($this->manager)->assertNotFound();
    $consent($this->headers, 1)->assertStatus(409)->assertJsonPath('reason_code', 'fee_changed');
    $consent($this->headers, yes: false)->assertStatus(422);
    expect(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->count())->toBe(0);

    $consent($this->headers)->assertOk()->assertJsonPath('data.appointment_id', $id);

    $row = DB::table('appointments')->first();
    expect([$row->status, $row->payer_type, $row->hmo_membership_id, $row->hmo_coverage_check_id])->toBe(['PENDING_PAYMENT', 'SELF_PAY', null, $check])
        ->and(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->count())->toBe(1)
        ->and(CarbonImmutable::parse(DB::table('appointment_slot_reservations')->value('expires_at'))->equalTo(CarbonImmutable::now()->addMinutes(10)))->toBeTrue()
        ->and(DB::table('payments')->count())->toBe(0);
    $consent($this->headers)->assertStatus(409);
    hmo_call('POST', 'payments', $this->headers, ['payable_type' => 'APPOINTMENT', 'payable_id' => $id, 'method' => 'GCASH'])->assertCreated();
});

it('expires an unanswered booking with its check, frees the time, and takes no late answer', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    $check = DB::table('hmo_coverage_checks')->value('id');
    $this->travel(25)->hours();
    hmo_decide(session_for(account(Role::Admin)), $check, 'VERIFIED')->assertStatus(409)->assertJsonPath('reason_code', 'coverage_closed');

    app(SlotHolds::class)->expireDue();

    expect(DB::table('appointments')->value('status'))->toBe('EXPIRED')->and(DB::table('hmo_coverage_checks')->value('status'))->toBe('EXPIRED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('OPEN');
});

it('clears the clinic\'s notes on the checks of an erased patient', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    hmo_call('PATCH', 'hmos/coverage-checks/'.DB::table('hmo_coverage_checks')->value('id'), $this->manager, ['status' => 'REJECTED', 'notes' => 'Synthetic note', 'loa_reference' => 'LOA-1'])->assertOk();
    expect(DB::table('hmo_coverage_checks')->value('notes_encrypted'))->not->toContain('Synthetic');

    app(ErasesPatientMemberships::class)->erasePatientMemberships($this->profile);

    expect(DB::table('hmo_coverage_checks')->first(['notes_encrypted', 'loa_reference_encrypted']))->toEqual((object) ['notes_encrypted' => null, 'loa_reference_encrypted' => null]);
});

it('indexes an HMO only for verified, in-date acceptance at that location (D-29)', function () {
    $keys = fn () => collect(app(DoctorDocuments::class)->forDoctor($this->doctor->id))->firstWhere('clinic_location_id', $this->locationId)['hmo_keys'] ?? [];
    $today = "{$this->hmo}:2027-03-03";
    expect($keys())->toContain($today)->toHaveCount(8);

    DB::table('hmo_doctor_acceptance')->update(['effective_until' => '2027-03-04']);
    expect($keys())->toBe([$today, "{$this->hmo}:2027-03-04"]);
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'PENDING', 'verified_by' => null, 'verified_at' => null]);
    expect($keys())->toBe([]);
});

it('moves a confirmed HMO visit only while the card, acceptance and accreditation hold on the new date', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    hmo_decide($this->manager, DB::table('hmo_coverage_checks')->value('id'), 'VERIFIED')->assertOk();
    $hold = hmo_hold($this->headers, $this->slots[3]);
    DB::table('hmo_memberships')->where('id', $this->card)->update(['retired_at' => now()]);
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => $hold])->assertStatus(422)->assertJsonPath('reason_code', 'membership_retired');

    DB::table('hmo_memberships')->where('id', $this->card)->update(['retired_at' => null]);
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => $hold])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
});
