<?php

use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;

/*
 * 6M-6: a doctor reads their own balance and payouts. The doctor comes from the session; nobody else's money is reachable.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    config(['payouts.account_change_hold_hours' => 0]);
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    $this->seed(SpecialtySeeder::class);
    [$this->doctor, $this->doctorHeaders] = payout_doctor();
    [, $this->makerHeaders] = admin_session(Role::FinanceOfficer);
    [, $this->checkerHeaders] = admin_session(Role::FinanceOfficer);
});

function mine(string $path, array $headers)
{
    fresh_session();

    return test()->getJson("/api/v1/doctors/me/{$path}", $headers);
}

it('shows my balance and masked account, never the account number or finance staff', function () {
    mine('earnings', $this->doctorHeaders)->assertOk()->assertJsonPath('data.account', null)->assertJsonPath('data.withdrawable.amount', 0);
    set_account($this->makerHeaders, $this->doctor->id)->assertOk();
    verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
    earn($this->doctor, 100000);

    $response = mine('earnings', $this->doctorHeaders)->assertOk()
        ->assertJsonPath('data.withdrawable', ['amount' => 100000, 'currency' => 'PHP', 'completed' => 100000, 'kept' => 0])
        ->assertJsonPath('data.account.masked_number', '•••• 8901')->assertJsonPath('data.account.verification_status', 'VERIFIED')
        ->assertJsonMissingPath('data.account.set_by')->assertJsonMissingPath('data.account.verified_by');

    expect($response->getContent())->not->toContain(PAYOUT_ACCOUNT_NUMBER);
});

it('lists only my payouts, without finance notes', function () {
    set_account($this->makerHeaders, $this->doctor->id)->assertOk();
    verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
    earn($this->doctor, 100000);
    fresh_session();
    po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertCreated();
    [, $otherHeaders] = payout_doctor();

    mine('payouts', $this->doctorHeaders)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.amount.amount', 60000)
        ->assertJsonPath('data.0.created_by', null)->assertJsonPath('data.0.can_approve', false);
    mine('payouts', $otherHeaders)->assertOk()->assertJsonPath('meta.total', 0);
    mine('payouts?status=PAID', $this->doctorHeaders)->assertOk()->assertJsonPath('meta.total', 0);
    mine('payouts?status=NOPE', $this->doctorHeaders)->assertStatus(422);
});

it('is for doctors only', function (string $who) {
    $headers = match ($who) {
        'patient' => signed_in(patient_account()),
        'finance' => $this->makerHeaders,
        'nobody' => [],
    };

    foreach (['earnings', 'payouts'] as $path) {
        mine($path, $headers)->assertStatus($who === 'nobody' ? 401 : 403);
    }
})->with(['patient', 'finance', 'nobody']);
