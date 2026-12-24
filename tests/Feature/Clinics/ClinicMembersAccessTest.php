<?php

use App\Modules\Rbac\Enums\Role;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Support\Facades\DB;

/*
 * Review userscope M-1 (rate limit only) and m-1: adding a member is limited per user, and the member list with its contact
 * details is returned only to a caller who holds users.view for the clinic, narrowed to that caller's locations.
 */

beforeEach(function () {
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinic, $this->locA, $this->manager] = clinic_with_manager();
    $this->locB = add_location($this->clinic, $this->manager, 'Branch B');
});

/** @return list<string> the emails in the member list the caller is shown */
function member_emails(string $clinicId, array $headers): array
{
    app('auth')->forgetGuards();

    return collect(test()->getJson("/api/v1/clinics/{$clinicId}/management", $headers)->assertOk()->json('data.members'))->pluck('email')->sort()->values()->all();
}

it('stops the 31st add in an hour, counted per user and including refused attempts', function () {
    $add = fn (string $email, array $headers) => $this->postJson("/api/v1/clinics/{$this->clinic}/members", ['email' => $email, 'member_role' => 'CLINIC_STAFF'], $headers);
    [, $other] = clinic_member($this->clinic, Role::ClinicManager);

    // One invitation and 29 refused repeats of it: both count.
    foreach (range(1, 30) as $i) {
        app('auth')->forgetGuards();
        $add('nobody@example.test', $this->manager)->assertStatus($i === 1 ? 201 : 422);
    }
    $person = patient_account();
    app('auth')->forgetGuards();
    $refused = $add($person->email, $this->manager)->assertStatus(429)->assertJsonPath('success', false)->assertJsonPath('code', 'RATE_LIMITED');
    // The window is one hour, not one minute.
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(3000)->toBeLessThanOrEqual(3600);
    expect(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(0);

    // Another manager has their own allowance.
    app('auth')->forgetGuards();
    $add($person->email, $other)->assertCreated();
});

it('gives clinic staff no member list', function () {
    [, $restricted] = clinic_member($this->clinic, Role::ClinicStaff, $this->locB);
    [, $wide] = clinic_member($this->clinic, Role::ClinicStaff);

    expect(member_emails($this->clinic, $restricted))->toBe([])->and(member_emails($this->clinic, $wide))->toBe([]);
});

it('narrows the member list to the locations where the caller holds users.view', function () {
    [$atA, $managerA] = clinic_member($this->clinic, Role::ClinicManager, $this->locA);
    [$atB] = clinic_member($this->clinic, Role::ClinicStaff, $this->locB);
    [$everywhere] = clinic_member($this->clinic, Role::ClinicStaff);
    $all = member_emails($this->clinic, $this->manager);

    // A clinic-wide manager and a global admin see every member.
    expect($all)->toHaveCount(4)->toContain($atA->email, $atB->email, $everywhere->email)
        ->and(member_emails($this->clinic, session_for(account(Role::Admin))))->toBe($all);
    // A manager of branch A sees A and the clinic-wide members, not branch B.
    expect(member_emails($this->clinic, $managerA))->toHaveCount(3)->toContain($atA->email, $everywhere->email);
    expect(in_array($atB->email, member_emails($this->clinic, $managerA), true))->toBeFalse();
});

it('narrows the list in the answer to a change as well', function () {
    [, $managerA] = clinic_member($this->clinic, Role::ClinicManager, $this->locA);
    [$atB] = clinic_member($this->clinic, Role::ClinicStaff, $this->locB);
    $person = patient_account();
    app('auth')->forgetGuards();

    $emails = collect($this->postJson("/api/v1/clinics/{$this->clinic}/members", ['email' => $person->email, 'member_role' => 'CLINIC_STAFF', 'clinic_location_id' => $this->locA], $managerA)
        ->assertCreated()->json('data.members'))->pluck('email');

    // The invited person is not a member yet (HAG-125); the list in the answer is still narrowed to location A.
    expect($emails->contains($person->email))->toBeFalse()->and($emails)->toHaveCount(2)->and($emails->contains($atB->email))->toBeFalse();
});

it('lists many members with the same number of queries as one', function () {
    $count = function (): int {
        app('auth')->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/clinics/{$this->clinic}/management", $this->manager)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // One frozen second: Sanctum's last_used_at write happens only when the second changes, which made the count differ by one.
    $this->freezeSecond();
    $count();
    $one = $count();
    foreach (range(1, 4) as $i) {
        clinic_member($this->clinic, Role::ClinicStaff, $this->locA);
    }

    expect($count())->toBe($one);
});
