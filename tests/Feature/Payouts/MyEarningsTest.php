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
        'clinic manager' => clinic_with_manager()[2],
        'nobody' => [],
    };

    foreach (['earnings', 'payouts'] as $path) {
        mine($path, $headers)->assertStatus($who === 'nobody' ? 401 : 403);
    }
})->with(['patient', 'finance', 'clinic manager', 'nobody']);

it('shows money still on hold and money waiting on a refund apart from what is owed', function () {
    earn($this->doctor, 100000);
    earn($this->doctor, 30000, completedAt: CarbonImmutable::now()->subHour());
    open_refund(earn($this->doctor, 20000)['payment']);

    mine('earnings', $this->doctorHeaders)->assertOk()
        ->assertJsonPath('data.withdrawable.amount', 100000)
        ->assertJsonPath('data.on_hold', ['amount' => 30000, 'currency' => 'PHP'])
        ->assertJsonPath('data.open_refunds', ['amount' => 20000, 'currency' => 'PHP']);
});

it("never counts another doctor's money", function () {
    earn($this->doctor, 100000);
    earn($this->doctor, 30000, completedAt: CarbonImmutable::now()->subHour());
    open_refund(earn($this->doctor, 20000)['payment']);
    [, $otherHeaders] = payout_doctor('Dr. Ben Cruz');

    mine('earnings', $otherHeaders)->assertOk()->assertJsonPath('data.withdrawable.amount', 0)
        ->assertJsonPath('data.on_hold.amount', 0)->assertJsonPath('data.open_refunds.amount', 0);
});

it('takes reserved and paid money off what is owed', function () {
    set_account($this->makerHeaders, $this->doctor->id)->assertOk();
    verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
    earn($this->doctor, 100000);
    fresh_session();
    $id = po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 60000])->assertCreated()->json('data.id');
    mine('earnings', $this->doctorHeaders)->assertOk()->assertJsonPath('data.withdrawable.amount', 40000);

    fresh_session();
    po('POST', "admin/payouts/{$id}/approve", $this->checkerHeaders, ['reason' => 'checked', 'expected_status' => 'DRAFT'])->assertOk();
    fresh_session();
    po('POST', "admin/payouts/{$id}/mark-paid", $this->makerHeaders, ['reason' => 'sent', 'expected_status' => 'APPROVED', 'bank_reference' => 'BANK-1'])->assertOk();
    mine('earnings', $this->doctorHeaders)->assertOk()->assertJsonPath('data.withdrawable.amount', 40000)->assertJsonPath('data.on_hold.amount', 0);
});

it('keeps finance notes out of an approved and a cancelled payout', function () {
    set_account($this->makerHeaders, $this->doctor->id)->assertOk();
    verify_account($this->checkerHeaders, $this->doctor->id)->assertOk();
    earn($this->doctor, 100000);
    $make = function () {
        fresh_session();

        return po('POST', 'admin/payouts', $this->makerHeaders, ['doctor_profile_id' => $this->doctor->id, 'amount' => 50000])->assertCreated()->json('data.id');
    };
    $approved = $make();
    fresh_session();
    po('POST', "admin/payouts/{$approved}/approve", $this->checkerHeaders, ['reason' => 'Internal approval note', 'expected_status' => 'DRAFT'])->assertOk();
    $cancelled = $make();
    fresh_session();
    po('POST', "admin/payouts/{$cancelled}/cancel", $this->checkerHeaders, ['reason' => 'Internal cancel note', 'expected_status' => 'DRAFT'])->assertOk();

    $response = mine('payouts', $this->doctorHeaders)->assertOk()->assertJsonPath('meta.total', 2);

    foreach ($response->json('data') as $payout) {
        expect($payout['approved_by'])->toBeNull()->and($payout['approval_note'])->toBeNull()->and($payout['cancel_reason'])->toBeNull();
    }
    expect($response->getContent())->not->toContain('Internal');
});
