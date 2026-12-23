<?php

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Hmo\Contracts\ErasesPatientMemberships;
use App\Modules\Hmo\ValueObjects\MembershipNumber;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Scheduling\Services\SlotHolds;
use App\Modules\Users\Models\User;
use App\Shared\Logging\RedactSensitiveData;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/* Regression tests of the sec-hmo7b1 and review-hmo7b1 findings. Fixtures and helpers: HmoBookingTest.php and Support/hmo.php. */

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
    $this->nextWeek = DB::table('doctor_availability_slots')->where('local_date', '2027-03-15')->orderBy('starts_at')->value('id');

    $this->patient = patient_account();
    $this->headers = session_for($this->patient);
    $this->profile = (string) PatientProfile::where('user_id', $this->patient->id)->value('id');
    $this->hmo = hmo_org();
    $this->card = hmo_membership($this->profile, $this->hmo);
    $this->reviewer = account(Role::Admin)->id;
    hmo_accept($this->doctor->id, $this->hmo, $this->locationId, $this->reviewer);
    hmo_accredit($this->locationId, $this->hmo, $this->reviewer);
});

function hmo_child(array $headers): string
{
    return hmo_call('POST', 'patients/me/dependents', $headers, ['first_name' => 'Ben', 'last_name' => 'Santos', 'date_of_birth' => '2020-01-01', 'relationship' => 'CHILD',
        'guardian_attestation' => true, 'guardian_attestation_version' => (string) config('mediconnect.dependents.guardian_attestation_version')])->assertCreated()->json('data.id');
}

function hmo_check_id(): string
{
    return (string) DB::table('hmo_coverage_checks')->value('id');
}

function hmo_edit(array $headers, string $card, array $body)
{
    return hmo_call('PATCH', "patients/me/hmo-memberships/{$card}", $headers, $body);
}

it('fixes a card while its visit is being checked and after it was confirmed, but not after a rejection', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    foreach ([['membership_number' => 'SYN-9999'], ['member_name' => 'Synthetic Other'], ['valid_until' => '2028-01-01'], ['hmo_plan_id' => null]] as $change) {
        hmo_edit($this->headers, $this->card, $change)->assertStatus(409)->assertJsonPath('reason_code', 'membership_in_use');
    }
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    hmo_edit($this->headers, $this->card, ['membership_number' => 'SYN-9999'])->assertStatus(409)->assertJsonPath('reason_code', 'membership_in_use');

    DB::table('hmo_coverage_checks')->update(['status' => 'REJECTED']);
    // The fixture's card holds placeholder text; the answer of an edit shows the card, so give it real ciphertext.
    DB::table('hmo_memberships')->update(['membership_number_encrypted' => Crypt::encryptString('SYN-0001'), 'member_name_encrypted' => Crypt::encryptString('Synthetic Member')]);
    hmo_edit($this->headers, $this->card, ['valid_until' => '2028-01-01'])->assertOk();
});

it('keeps a moved HMO visit CONFIRMED and asks the clinic again, on another date or the same one', function (int $slot) {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    hmo_answer($this->manager, hmo_check_id(), ['status' => 'VERIFIED', 'loa_reference' => 'LOA-1', 'notes' => 'Synthetic'])->assertOk();
    DB::table('hmo_doctor_acceptance')->update(['loa_required' => true]);
    $hold = hmo_hold($this->headers, $slot === 0 ? $this->nextWeek : $this->slots[$slot]);

    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => $hold])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

    $check = DB::table('hmo_coverage_checks')->sole();
    expect([$check->status, $check->loa_required, $check->loa_reference_encrypted, $check->notes_encrypted, $check->checked_by, $check->expires_at])->toBe(['PENDING', true, null, null, null, null]);
    expect(DB::table('appointment_slot_reservations')->where('id', $hold)->value('status'))->toBe('CONVERTED')
        ->and(DB::table('doctor_availability_slots')->where('id', $this->slots[0])->value('status'))->toBe('OPEN');
    // The clinic can answer again; an LOA is now required.
    hmo_decide($this->manager, $check->id, 'VERIFIED')->assertStatus(422)->assertJsonPath('reason_code', 'loa_reference_required');
    hmo_answer($this->manager, $check->id, ['status' => 'VERIFIED', 'loa_reference' => 'LOA-2'])->assertOk();
    expect(DB::table('appointments')->value('status'))->toBe('CONFIRMED');
})->with(['another date' => 0, 'same date' => 3]);

it('lets a moved visit with rejected coverage be checked in', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->slots[3])])->assertOk();
    hmo_decide($this->manager, hmo_check_id(), 'REJECTED')->assertOk();

    $this->travelTo(CarbonImmutable::parse('2027-03-08 09:00', 'Asia/Manila'));
    $staff = session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]);
    hmo_call('POST', "appointments/{$id}/check-in", $staff)->assertOk()->assertJsonPath('data.status', 'CHECKED_IN');
});

it('refuses a VERIFIED answer once the acceptance or accreditation is gone', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING']);
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertStatus(409)->assertJsonPath('reason_code', 'clinic_not_accredited');
    expect(DB::table('hmo_coverage_checks')->value('status'))->toBe('PENDING');
});

it('notifies once per new failed answer', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    hmo_decide($this->manager, hmo_check_id(), 'UNAVAILABLE')->assertOk();
    hmo_decide($this->manager, hmo_check_id(), 'UNAVAILABLE')->assertOk();
    expect(DB::table('notifications')->where('type', 'appointments.needs_attention')->count())->toBe(1);
});

it('caps upcoming HMO visits per patient, without blocking other holds or a move', function () {
    $first = hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated()->json('data.id');
    foreach ([1, 2] as $i) {
        hmo_book($this->headers, $this->slots[$i], $this->card)->assertCreated();
    }
    hmo_book($this->headers, $this->slots[3], $this->card)->assertStatus(422)
        ->assertJsonPath('errors.reservation_id.0', 'This patient already has 3 upcoming HMO appointments. Cancel one or pay for this one yourself.');
    // The refused booking left its hold; one more ordinary hold still fits, and it can move a visit.
    $hold = hmo_hold($this->headers, $this->slots[4]);
    hmo_call('POST', "appointments/{$first}/reschedule", $this->headers, ['reservation_id' => $hold])->assertOk();
});

it('caps upcoming HMO visits across one account\'s patients', function () {
    config(['hmo.limits.upcoming_per_account' => 1]);
    $child = hmo_child($this->headers);
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    $hold = hmo_call('POST', 'availability/holds', $this->headers, ['slot_id' => $this->slots[1], 'patient_profile_id' => $child])->assertCreated()->json('data.reservation_id');
    hmo_call('POST', 'appointments', $this->headers, ['reservation_id' => $hold, 'payer_type' => 'HMO', 'hmo_membership_id' => hmo_membership($child, $this->hmo, hash: 'b')])->assertStatus(422)
        ->assertJsonPath('errors.reservation_id.0', 'Your account already has 1 upcoming HMO appointments. Cancel one or pay for this one yourself.');
});

it('caps the holds of one account across its dependants', function () {
    $hold = function (int $i, string $profile) {
        return app(SlotHolds::class)->hold($this->slots[$i], $profile, $this->patient);
    };
    $others = [];
    foreach ([1, 2] as $i) {
        [, , $others[]] = hmo_patient();
    }
    $hold(0, $this->profile);
    $hold(1, $this->profile);
    $hold(2, $others[0]);
    $hold(3, $others[0]);
    expect(fn () => $hold(4, $others[1]))->toThrow(ValidationException::class);
});

it('can be answered after UNAVAILABLE, never by the patient', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    app(RoleAssignment::class)->assignApproved($this->patient, Role::Admin);
    hmo_decide($this->headers, hmo_check_id(), 'VERIFIED')->assertForbidden();
    hmo_decide($this->manager, hmo_check_id(), 'UNAVAILABLE')->assertOk();
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    expect(DB::table('hmo_coverage_checks')->value('status'))->toBe('VERIFIED');
});

it('lets a guardian consent for a dependant only while the link is authorized', function () {
    $child = hmo_child($this->headers);
    $hold = hmo_call('POST', 'availability/holds', $this->headers, ['slot_id' => $this->slots[0], 'patient_profile_id' => $child])->assertCreated()->json('data.reservation_id');
    hmo_call('POST', 'appointments', $this->headers, ['reservation_id' => $hold, 'payer_type' => 'HMO', 'hmo_membership_id' => hmo_membership($child, $this->hmo, hash: 'b')])->assertCreated();
    hmo_decide($this->manager, hmo_check_id(), 'REJECTED')->assertOk();
    $consent = fn () => hmo_call('POST', 'hmos/coverage-checks/'.hmo_check_id().'/self-pay-consent', $this->headers, ['consent' => true, 'accepted_fee_amount' => 65000]);

    $link = (array) DB::table('dependents')->where('dependent_patient_profile_id', $child)->first();
    hmo_call('DELETE', "patients/me/dependents/{$child}", $this->headers)->assertOk();
    $consent()->assertNotFound();
    expect(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->count())->toBe(0);

    DB::table('dependents')->where('dependent_patient_profile_id', $child)->update(array_diff_key($link, ['id' => true]));
    $consent()->assertOk();
    expect(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->value('subject_patient_profile_id'))->toBe($child);
});

it('refuses an answer for a time the visit has left', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $check = hmo_check_id();
    $seen = hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $this->manager)->json('data.0.appointment.starts_at');
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk();

    hmo_call('PATCH', "hmos/coverage-checks/{$check}", $this->manager, ['status' => 'VERIFIED', 'expected_starts_at' => $seen])->assertStatus(409)->assertJsonPath('reason_code', 'visit_moved');
    hmo_call('PATCH', "hmos/coverage-checks/{$check}", $this->manager, ['status' => 'REJECTED'])->assertStatus(422)->assertJsonPath('reason_code', 'expected_starts_at_required');
    expect(DB::table('hmo_coverage_checks')->value('status'))->toBe('PENDING');
    hmo_decide($this->manager, $check, 'VERIFIED')->assertOk();
});

it('moves a visit the patient agreed to pay for without any HMO check, keeping the check and consent', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    hmo_decide($this->manager, hmo_check_id(), 'REJECTED')->assertOk();
    hmo_call('POST', 'hmos/coverage-checks/'.hmo_check_id().'/self-pay-consent', $this->headers, ['consent' => true, 'accepted_fee_amount' => 65000])->assertOk();
    $before = DB::table('hmo_coverage_checks')->sole();
    DB::table('hmo_memberships')->update(['retired_at' => now()]);
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING']);

    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');

    expect(DB::table('hmo_coverage_checks')->sole())->toEqual($before);
});

it('locks the check before the card when a visit moves, the order an erasure uses', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $hold = hmo_hold($this->headers, $this->slots[3]);
    DB::enableQueryLog();

    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => $hold])->assertOk();

    $sql = array_column(DB::getQueryLog(), 'query');
    $first = fn (string $table, string $lock) => array_key_first(array_filter($sql, fn (string $q) => str_contains($q, "from \"{$table}\"") && str_contains($q, $lock)));
    expect($first('hmo_coverage_checks', 'for update'))->toBeLessThan($first('hmo_memberships', 'for share'));
});

it('lets a card be edited once its verified visit ended, and the check keeps what was verified', function () {
    DB::table('hmo_memberships')->update(['membership_number_encrypted' => Crypt::encryptString('SYN-0001'), 'member_name_encrypted' => Crypt::encryptString('Synthetic Member'),
        'membership_number_last4' => '0001', 'valid_until' => '2027-12-31']);
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    DB::table('appointments')->update(['status' => 'COMPLETED']);

    hmo_edit($this->headers, $this->card, ['membership_number' => 'SYN-9999', 'valid_until' => '2028-12-31'])->assertOk();

    $check = DB::table('hmo_coverage_checks')->sole();
    expect([$check->status, $check->card_last4, $check->card_valid_until])->toBe(['VERIFIED', '0001', '2027-12-31']);
    hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}&status=VERIFIED", $this->manager)->assertOk();
});

it('adds nothing to money or payouts when an HMO visit is completed, a no-show or cancelled by the provider', function (string $end) {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $doctor = session_for(User::findOrFail($this->doctor->user_id));
    $post = fn (array $headers, string $action, array $body = []) => hmo_call('POST', "appointments/{$id}/{$action}", $headers, $body);

    if ($end === 'COMPLETED') {
        $this->travelTo(CarbonImmutable::parse('2027-03-08 09:00', 'Asia/Manila'));
        $doctor = session_for(User::findOrFail($this->doctor->user_id));
        $post(session_for(clinic_member($this->clinicId, Role::ClinicStaff)[0]), 'check-in')->assertOk();
        $post($doctor, 'complete')->assertOk();
    } elseif ($end === 'NO_SHOW') {
        $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00', 'Asia/Manila'));
        $doctor = session_for(User::findOrFail($this->doctor->user_id));
        $post($doctor, 'no-show')->assertOk();
    } else {
        $post($doctor, 'cancel', ['reason' => 'DOCTOR_UNAVAILABLE'])->assertOk();
    }

    expect(DB::table('appointments')->value('status'))->toBe($end)
        ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('refunds')->count())->toBe(0)
        ->and(DB::table('financial_ledger')->count())->toBe(0);
    $this->travel(10)->days();
    [, $finance] = admin_session(Role::FinanceOfficer);
    expect(withdrawable($finance, $this->doctor->id))->toBe(0);
})->with(['completed' => 'COMPLETED', 'no-show' => 'NO_SHOW', 'provider cancel' => 'CANCELLED']);

it('records who read the check list', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $this->manager)->assertOk();
    expect(DB::table('audit_logs')->where('action', 'hmo.coverage_checks_viewed')->count())->toBe(1);
});

it('ties a check to the patient of its card and visit in the database', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    [, , $other] = hmo_patient();
    expect(fn () => DB::transaction(fn () => DB::table('hmo_coverage_checks')->update(['patient_profile_id' => $other])))->toThrow(QueryException::class);
});

it('erases the checks and the cards of a patient', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    app(ErasesPatientMemberships::class)->erasePatientMemberships($this->profile);
    expect(DB::table('hmo_memberships')->value('retired_at'))->not->toBeNull();
});

it('redacts the LOA reference from logs', function () {
    expect(RedactSensitiveData::scrubArray(['loa_reference' => 'LOA-1', 'loa_reference_encrypted' => 'x']))
        ->toBe(['loa_reference' => RedactSensitiveData::REDACTED, 'loa_reference_encrypted' => RedactSensitiveData::REDACTED]);
});

it('drops a doctor from HMO search when the location is inactive, and ends keys with the plan', function () {
    $eligibility = app(HmoEligibility::class);
    expect($eligibility->doctorsAccepting($this->hmo, '2027-03-03'))->toContain($this->doctor->id);
    $plan = (string) Str::uuid7();
    DB::table('hmo_plans')->insert(['id' => $plan, 'hmo_id' => $this->hmo, 'plan_name' => 'Synthetic Plan', 'verification_status' => 'VERIFIED', 'effective_until' => '2027-03-05', 'source_reference' => 'Synthetic']);
    DB::table('hmo_doctor_acceptance')->update(['hmo_plan_id' => $plan]);
    expect($eligibility->acceptedBy($this->doctor->id, '2027-03-03', '2027-03-10')[0]->effectiveUntil)->toBe('2027-03-05');

    DB::table('clinic_locations')->where('id', $this->locationId)->update(['status' => 'INACTIVE']);
    expect($eligibility->doctorsAccepting($this->hmo, '2027-03-03'))->toBe([])
        ->and($eligibility->acceptedBy($this->doctor->id, '2027-03-03', '2027-03-10'))->toBe([]);
});

/* Phase 7 gate review: M-1 (merge), O-2 (moves) and O-1 (organizations the register no longer lists). */

function hmo_merge_into(string $source, string $destination)
{
    [, $admin] = admin_session();

    return hmo_call('POST', "admin/hmos/{$source}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => 'Same organization under an old brand'])->assertOk()->json('data.moved_counts');
}

function hmo_waiting_accreditation(string $locationId, string $hmoId, string $by, array $extra = []): string
{
    $id = (string) Str::uuid7();
    DB::table('hmo_clinic_accreditations')->insert(['id' => $id, 'clinic_location_id' => $locationId, 'hmo_id' => $hmoId, 'effective_from' => '2027-01-01',
        'verification_status' => 'PENDING', 'created_by' => $by, 'created_at' => now(), 'updated_at' => now(), ...$extra]);

    return $id;
}

it('keeps booked visits usable when a merge meets a waiting row for the same start date (M-1)', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated()->json('data.id');
    $destination = hmo_org('Sinag Care');
    $waiting = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['verification_status' => 'SELF_REPORTED']);
    $pending = hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['replaced_hmo_doctor_acceptance' => 1, 'replaced_hmo_clinic_accreditations' => 1, 'hmo_doctor_acceptance' => 1,
        'hmo_clinic_accreditations' => 1, 'skipped_hmo_doctor_acceptance' => 0, 'skipped_hmo_clinic_accreditations' => 0]);

    expect(DB::table('hmo_doctor_acceptance')->where('id', $waiting)->value('verification_status'))->toBe('EXPIRED')
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $pending)->value('verification_status'))->toBe('EXPIRED')
        ->and(DB::table('hmo_accreditation_events')->where('hmo_clinic_accreditation_id', $pending)->value('to_status'))->toBe('EXPIRED')
        ->and(DB::table('hmo_doctor_acceptance')->where('hmo_id', $destination)->where('verification_status', 'VERIFIED')->count())->toBe(1);
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk();
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    hmo_book($this->headers, $this->slots[1], $this->card)->assertCreated();
});

it('keeps the longer of two verified rows in a merge, and leaves a waiting source row behind', function () {
    $destination = hmo_org('Sinag Care');
    $short = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['effective_until' => '2027-03-09']);
    // At the destination the accreditation is verified without an end; the source's own ends sooner, so nothing is replaced.
    hmo_accredit($this->locationId, $destination, $this->reviewer);
    DB::table('hmo_clinic_accreditations')->where('hmo_id', $this->hmo)->update(['effective_until' => '2027-03-09']);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['replaced_hmo_doctor_acceptance' => 1, 'replaced_hmo_clinic_accreditations' => 0, 'skipped_hmo_clinic_accreditations' => 1]);

    $ended = DB::table('hmo_doctor_acceptance')->where('id', $short)->first();
    expect([$ended->verification_status, $ended->verified_at, $ended->effective_until])->toBe(['EXPIRED', null, '2027-03-03']);
    hmo_book($this->headers, $this->nextWeek, $this->card)->assertCreated();
});

it('books and answers with a card a merge had to leave behind, shown under the organization it became (M-1)', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $destination = hmo_org('Sinag Care');
    hmo_membership($this->profile, $destination); // the same number at the destination
    expect(hmo_merge_into($this->hmo, $destination)['skipped_hmo_memberships'])->toBe(1);
    expect(DB::table('hmo_memberships')->where('id', $this->card)->value('hmo_id'))->toBe($this->hmo);

    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk();
    hmo_book($this->headers, $this->slots[1], $this->card)->assertCreated();

    DB::table('hmo_memberships')->update(['membership_number_encrypted' => Crypt::encryptString('SYN-0001'), 'member_name_encrypted' => Crypt::encryptString('Synthetic Member')]);
    $card = collect(hmo_call('GET', 'patients/me/hmo-memberships', $this->headers)->assertOk()->json('data'))->firstWhere('id', $this->card);
    expect($card['hmo'])->toBe(['id' => $destination, 'name' => 'Sinag Care', 'listed' => true, 'regulator_not_listed' => false]);
});

it('moves an HMO visit whatever its card, acceptance or accreditation says, and asks the clinic again (O-2)', function (string $table, array $change, string $reason) {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    hmo_answer($this->manager, hmo_check_id(), ['status' => 'VERIFIED', 'loa_reference' => 'LOA-1'])->assertOk();
    $before = (array) DB::table($table)->first(array_keys($change));
    DB::table($table)->update($change);

    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk()
        ->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.payer_type', 'HMO');

    $check = DB::table('hmo_coverage_checks')->sole();
    expect([$check->status, $check->loa_required, $check->loa_reference_encrypted, $check->self_pay_fallback_consent_id])->toBe(['PENDING', null, null, null])
        ->and(DB::table('payments')->count())->toBe(0)->and(DB::table('consent_records')->where('consent_type', 'SELF_PAY_FALLBACK')->count())->toBe(0);
    // Coverage is still never confirmed on something that does not hold; when it holds again, its LOA rule applies.
    hmo_decide($this->manager, $check->id, 'VERIFIED')->assertStatus(409)->assertJsonPath('reason_code', $reason);
    DB::table($table)->update($before);
    DB::table('hmo_doctor_acceptance')->update(['loa_required' => true]);
    hmo_decide($this->manager, $check->id, 'VERIFIED')->assertStatus(422)->assertJsonPath('reason_code', 'loa_reference_required');
    hmo_decide($this->manager, $check->id, 'REJECTED')->assertOk();
    hmo_call('POST', "hmos/coverage-checks/{$check->id}/self-pay-consent", $this->headers, ['consent' => true, 'accepted_fee_amount' => 65000])->assertOk();
})->with([
    'removed card' => ['hmo_memberships', ['retired_at' => '2027-03-03 00:00:00+00'], 'membership_retired'],
    'card ends before the new date' => ['hmo_memberships', ['valid_until' => '2027-03-10'], 'membership_not_valid_on_date'],
    'acceptance ended' => ['hmo_doctor_acceptance', ['effective_until' => '2027-03-10'], 'hmo_not_accepted'],
    'accreditation withdrawn' => ['hmo_clinic_accreditations', ['verification_status' => 'REJECTED'], 'clinic_not_accredited'],
]);

it('shows an organization the register no longer lists with a warning, refuses it for a new visit, and keeps booked ones (O-1)', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    DB::table('hmo_memberships')->update(['membership_number_encrypted' => Crypt::encryptString('SYN-0001'), 'member_name_encrypted' => Crypt::encryptString('Synthetic Member')]);
    $flags = fn () => [
        hmo_call('GET', "hmos/{$this->hmo}", $this->headers)->assertOk()->json('data.regulator_not_listed'),
        hmo_call('GET', 'hmos', $this->headers)->assertOk()->json('data.0.regulator_not_listed'),
        hmo_call('POST', 'hmos/match', $this->headers, ['input' => 'Bituin Health Plans'])->assertOk()->json('data.candidates.0.regulator_not_listed'),
        hmo_call('POST', 'hmos/submissions', $this->headers, ['input' => 'Bituin Health Plans'])->assertOk()->json('data.hmo.regulator_not_listed'),
        hmo_call('GET', 'patients/me/hmo-memberships', $this->headers)->assertOk()->json('data.0.hmo.regulator_not_listed'),
        hmo_call('GET', "doctors/{$this->doctor->id}/accepted-hmos", [])->assertOk()->json('data.0.hmo.regulator_not_listed'),
        hmo_call('GET', "clinics/{$this->clinicId}/accredited-hmos", [])->assertOk()->json('data.0.hmo.regulator_not_listed'),
    ];
    expect($flags())->each->toBeFalse();
    DB::table('hmos')->update(['regulatory_status' => 'NOT_LISTED']);
    expect($flags())->each->toBeTrue();

    hmo_book($this->headers, $this->slots[1], $this->card)->assertStatus(422)->assertJsonPath('reason_code', 'hmo_not_on_register');
    expect(DB::table('appointments')->count())->toBe(1);
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    hmo_decide($this->manager, hmo_check_id(), 'VERIFIED')->assertOk();
});

/* Review of the gate fixes: m-1 to m-8 and n-2. */

it('ends a waiting source row that clashes at the destination, so nothing undecided stays on the merged organization (m-1)', function () {
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null]);
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING']);
    $destination = hmo_org('Sinag Care');
    hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['verification_status' => 'SELF_REPORTED']);
    hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['ended_hmo_doctor_acceptance' => 1, 'ended_hmo_clinic_accreditations' => 1,
        'skipped_hmo_doctor_acceptance' => 0, 'skipped_hmo_clinic_accreditations' => 0]);
    expect(DB::table('hmo_doctor_acceptance')->whereIn('verification_status', ['SELF_REPORTED', 'PENDING'])->pluck('hmo_id')->all())->toBe([$destination])
        ->and(DB::table('hmo_clinic_accreditations')->where('verification_status', 'PENDING')->pluck('hmo_id')->all())->toBe([$destination])
        ->and(DB::table('hmo_accreditation_events')->where('to_status', 'EXPIRED')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'hmo.acceptance_ended')->count())->toBe(1);
});

it('lets an administrator reject or withdraw a row an earlier merge left on the merged organization, never verify it (m-1)', function () {
    $destination = hmo_org('Sinag Care');
    DB::table('hmos')->where('id', $this->hmo)->update(['status' => 'MERGED', 'merged_into_hmo_id' => $destination, 'is_active' => false]);
    $acceptance = (string) DB::table('hmo_doctor_acceptance')->value('id');
    $waiting = hmo_waiting_accreditation($this->locationId, $this->hmo, $this->reviewer, ['effective_from' => '2027-02-01']);
    [, $admin] = admin_session();

    hmo_call('POST', "admin/hmo-reviews/accreditations/{$waiting}/verify", $admin)->assertStatus(409)->assertJsonPath('reason_code', 'hmo_merged');
    hmo_call('POST', "admin/hmo-reviews/accreditations/{$waiting}/reject", $admin, ['note' => 'Merged organization'])->assertOk();
    hmo_call('POST', "admin/hmo-reviews/acceptances/{$acceptance}/reject", $admin, ['note' => 'Merged organization'])->assertOk();
});

it('does not let a lapsed verified row end a waiting renewal, and counts a longer request a merge replaced (m-2)', function () {
    DB::table('hmo_doctor_acceptance')->update(['effective_until' => '2027-03-02']);
    DB::table('hmo_clinic_accreditations')->update(['effective_until' => '2027-03-31']);
    $destination = hmo_org('Sinag Care');
    $renewal = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['verification_status' => 'SELF_REPORTED', 'effective_until' => '2027-12-31']);
    $pending = hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer, ['effective_until' => '2027-12-31']);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['replaced_hmo_doctor_acceptance' => 0, 'ended_hmo_doctor_acceptance' => 1,
        'replaced_hmo_clinic_accreditations' => 1, 'replaced_longer_waiting_requests' => 1, 'replaced_by_waiting_request' => 0]);
    expect(DB::table('hmo_doctor_acceptance')->where('id', $renewal)->value('verification_status'))->toBe('SELF_REPORTED')
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $pending)->value('verification_status'))->toBe('EXPIRED');
});

it('does not let a lapsed verified row at the destination end a waiting renewal at the source (final review m-1)', function () {
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null, 'effective_until' => '2027-12-31']);
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING', 'effective_until' => '2027-12-31']);
    $renewals = [DB::table('hmo_doctor_acceptance')->value('id'), DB::table('hmo_clinic_accreditations')->value('id')];
    $destination = hmo_org('Sinag Care');
    $lapsedAcceptance = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['effective_until' => '2027-03-02']);
    $lapsedAccreditation = hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer, ['verification_status' => 'VERIFIED', 'effective_until' => '2027-03-02']);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['lapsed_replaced_by_waiting_request' => 2, 'replaced_hmo_doctor_acceptance' => 0, 'replaced_hmo_clinic_accreditations' => 0,
        'ended_hmo_doctor_acceptance' => 0, 'ended_hmo_clinic_accreditations' => 0, 'hmo_doctor_acceptance' => 1, 'hmo_clinic_accreditations' => 1]);

    expect(DB::table('hmo_doctor_acceptance')->where('id', $renewals[0])->first(['hmo_id', 'verification_status']))->toEqual((object) ['hmo_id' => $destination, 'verification_status' => 'SELF_REPORTED'])
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $renewals[1])->first(['hmo_id', 'verification_status']))->toEqual((object) ['hmo_id' => $destination, 'verification_status' => 'PENDING'])
        ->and(DB::table('hmo_doctor_acceptance')->where('id', $lapsedAcceptance)->value('verification_status'))->toBe('EXPIRED')
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $lapsedAccreditation)->value('verification_status'))->toBe('EXPIRED');
});

it('counts a longer waiting source request that a merge ended (final review m-1)', function () {
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING', 'effective_until' => '2027-12-31']);
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null, 'effective_until' => '2027-12-31']);
    $destination = hmo_org('Sinag Care');
    hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['effective_until' => '2027-06-30']);
    hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer, ['verification_status' => 'VERIFIED', 'effective_until' => '2027-06-30']);

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['ended_hmo_doctor_acceptance' => 1, 'ended_hmo_clinic_accreditations' => 1, 'replaced_longer_waiting_requests' => 2]);
});

it('keeps the waiting request that asks for the longer period (7C-2 review m-5)', function (?string $sourceUntil) {
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING', 'effective_until' => $sourceUntil]);
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null, 'effective_until' => $sourceUntil]);
    $longer = [DB::table('hmo_doctor_acceptance')->value('id'), DB::table('hmo_clinic_accreditations')->value('id')];
    $destination = hmo_org('Sinag Care');
    $shorter = [hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['verification_status' => 'SELF_REPORTED', 'effective_until' => '2027-06-30']),
        hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer, ['effective_until' => '2027-06-30'])];

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['replaced_by_waiting_request' => 2, 'replaced_hmo_doctor_acceptance' => 1, 'replaced_hmo_clinic_accreditations' => 1,
        'ended_hmo_doctor_acceptance' => 0, 'ended_hmo_clinic_accreditations' => 0, 'lapsed_replaced_by_waiting_request' => 0]);
    expect(DB::table('hmo_doctor_acceptance')->where('id', $longer[0])->value('hmo_id'))->toBe($destination)
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $longer[1])->value('hmo_id'))->toBe($destination)
        ->and(DB::table('hmo_doctor_acceptance')->where('id', $shorter[0])->value('verification_status'))->toBe('EXPIRED')
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $shorter[1])->value('verification_status'))->toBe('EXPIRED');
})->with(['2027-12-31', null]);

it('keeps a longer waiting request at the destination and ends the shorter source one (late review n-3)', function () {
    DB::table('hmo_clinic_accreditations')->update(['verification_status' => 'PENDING', 'effective_until' => '2027-06-30']);
    DB::table('hmo_doctor_acceptance')->update(['verification_status' => 'SELF_REPORTED', 'verified_by' => null, 'verified_at' => null, 'effective_until' => '2027-06-30']);
    $destination = hmo_org('Sinag Care');
    $longer = [hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['verification_status' => 'SELF_REPORTED', 'effective_until' => '2027-12-31']),
        hmo_waiting_accreditation($this->locationId, $destination, $this->reviewer, ['effective_until' => '2027-12-31'])];

    expect(hmo_merge_into($this->hmo, $destination))->toMatchArray(['replaced_hmo_doctor_acceptance' => 0, 'replaced_hmo_clinic_accreditations' => 0,
        'ended_hmo_doctor_acceptance' => 1, 'ended_hmo_clinic_accreditations' => 1]);
    expect(DB::table('hmo_doctor_acceptance')->where('id', $longer[0])->value('verification_status'))->toBe('SELF_REPORTED')
        ->and(DB::table('hmo_clinic_accreditations')->where('id', $longer[1])->value('verification_status'))->toBe('PENDING');
});

it('records which acceptance a merge ended and who had verified it (m-3)', function () {
    $destination = hmo_org('Sinag Care');
    $short = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['effective_until' => '2027-03-09']);
    hmo_merge_into($this->hmo, $destination);

    $log = DB::table('audit_logs')->where('action', 'hmo.acceptance_ended')->sole();
    $merge = DB::table('hmo_merge_history')->sole();
    expect($log->subject_id)->toBe($short)
        ->and(json_decode($log->changes, true))->toMatchArray(['from' => 'VERIFIED', 'verified_by' => $this->reviewer, 'because' => 'merge', 'merge_id' => $merge->id, 'destination_hmo_id' => $destination]);
});

it('keeps the approval (LOA) rule of a verified row that loses in a merge (n-2)', function (string $winner) {
    $destination = hmo_org('Sinag Care');
    $other = hmo_accept($this->doctor->id, $destination, $this->locationId, $this->reviewer, ['effective_until' => $winner === 'source' ? '2027-06-30' : null]);
    DB::table('hmo_doctor_acceptance')->where('hmo_id', $this->hmo)->update(['effective_until' => $winner === 'source' ? null : '2027-06-30']);
    DB::table('hmo_doctor_acceptance')->where('hmo_id', $winner === 'source' ? $destination : $this->hmo)->update(['loa_required' => true]);

    expect(hmo_merge_into($this->hmo, $destination)['loa_required_kept_hmo_doctor_acceptance'])->toBe(1);
    $live = DB::table('hmo_doctor_acceptance')->where('hmo_id', $destination)->where('verification_status', 'VERIFIED')->sole();
    expect($live->loa_required)->toBeTrue()->and($live->id === $other)->toBe($winner === 'destination');
})->with(['source', 'destination']);

it('refuses to merge a listed organization into one the register does not list (m-4)', function () {
    $destination = hmo_org('Sinag Care');
    DB::table('hmos')->where('id', $destination)->update(['regulatory_status' => 'NOT_LISTED']);
    [, $admin] = admin_session();

    hmo_call('POST', "admin/hmos/{$this->hmo}/merge", $admin, ['destination_hmo_id' => $destination, 'reason' => 'Wrong direction'])
        ->assertStatus(422)->assertJsonPath('reason_code', 'destination_not_on_register');
    expect(DB::table('hmo_merge_history')->count())->toBe(0);
});

it('shows staff the organization a left-behind card belongs to now, and treats its copies as one card (m-5, m-8, n-1)', function () {
    hmo_book($this->headers, $this->slots[0], $this->card)->assertCreated();
    $destination = hmo_org('Sinag Care');
    $copy = hmo_membership($this->profile, $destination);
    hmo_merge_into($this->hmo, $destination);

    hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $this->manager)->assertOk()->assertJsonPath('data.0.hmo_name', 'Sinag Care');

    $child = hmo_child($this->headers);
    hmo_call('POST', 'patients/me/hmo-memberships', $this->headers, ['patient_profile_id' => $child, 'hmo_id' => $destination, 'membership_number' => 'SYN-7777',
        'member_name' => 'Synthetic Child', 'principal_member_id' => $this->card, 'relationship_to_principal' => 'CHILD'])->assertCreated();

    DB::table('hmo_memberships')->where('id', $this->card)->update(['membership_number_hash' => MembershipNumber::from('SYN-0001')->blindIndexes()[0]]);
    DB::table('hmo_memberships')->where('id', $copy)->update(['retired_at' => now()]);
    hmo_call('POST', 'patients/me/hmo-memberships', $this->headers, ['patient_profile_id' => $this->profile, 'hmo_id' => $destination, 'membership_number' => 'SYN-0001',
        'member_name' => 'Synthetic Member'])->assertStatus(409)->assertJsonPath('reason_code', 'membership_exists');
});

it('tells staff and the patient why a moved visit cannot be confirmed (m-6)', function () {
    $id = hmo_book($this->headers, $this->slots[0], $this->card)->json('data.id');
    $list = fn () => hmo_call('GET', "hmos/coverage-checks?clinic_location_id={$this->locationId}", $this->manager)->assertOk()->json('data.0.blocking_reason');
    expect($list())->toBeNull();

    DB::table('hmo_memberships')->where('id', $this->card)->update(['valid_until' => '2027-03-10']);
    hmo_call('POST', "appointments/{$id}/reschedule", $this->headers, ['reservation_id' => hmo_hold($this->headers, $this->nextWeek)])->assertOk();
    expect($list()['code'])->toBe('membership_not_valid_on_date');
    hmo_call('GET', "appointments/{$id}", $this->headers)->assertOk()->assertJsonPath('data.coverage.blocking_reason.code', 'membership_not_valid_on_date');
});
