<?php

use App\Modules\Clinics\Exceptions\InvalidInvitationState;
use App\Modules\Clinics\Jobs\NotifyClinicInvitee;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use App\Shared\Services\Fingerprint;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * Review userscope M-1 (owner 2026-12-24, HAG-125): a person accepts an invitation before they are a clinic member. The clinic learns
 * nothing about the address it typed: not whether it has an account, and no name or contact of its owner until that person accepts.
 */

beforeEach(function () {
    seed_roles();
    fake_messages();
    $this->seed(SchedulingPolicySeeder::class);
    [$this->clinic, $this->locA, $this->manager] = clinic_with_manager();
});

/** Moves every invitation to the end of its lifetime (moving the clock would also end the sessions). */
function lapse_invitations(): void
{
    DB::table('clinic_member_invitations')->update(['expires_at' => now()]);
}

function invite_person(array $body, ?array $headers = null, ?string $clinicId = null): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/clinics/'.($clinicId ?? test()->clinic).'/members', ['member_role' => 'CLINIC_STAFF', ...$body], $headers ?? test()->manager);
}

function invite_call(string $method, string $path, array $headers): TestResponse
{
    app('auth')->forgetGuards();

    return test()->json($method, '/api/v1/'.$path, [], $headers);
}

/** @return array<int, array<string, mixed>> the clinic's waiting invitations as the caller sees them */
function waiting(?array $headers = null, ?string $clinicId = null): array
{
    return invite_call('GET', 'clinics/'.($clinicId ?? test()->clinic).'/member-invitations', $headers ?? test()->manager)->assertOk()->json('data');
}

/** A stranger with a verified mobile and email, and a name the clinic must not learn. */
function stranger(Role ...$roles): User
{
    $user = patient_account();
    $user->profile()->update(['first_name' => 'Zenaida', 'last_name' => 'Villaflor']);
    $user->forceFill(['email' => 'zenaida.private@example.test', 'mobile_verified_at' => now()])->save();
    foreach ($roles as $role) {
        app(RoleAssignment::class)->assignApproved($user, $role);
    }

    return $user->refresh();
}

it('gives a stranger added by mobile no role, and shows the clinic nothing about them', function () {
    $person = stranger();

    $answer = invite_person(['mobile' => $person->mobile_e164])->assertCreated();

    expect($person->refresh()->getRoleNames()->all())->toBe(['PATIENT'])
        ->and(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(0);
    $seen = [$answer->getContent(), invite_call('GET', "clinics/{$this->clinic}/management", $this->manager)->assertOk()->getContent(), json_encode(waiting())];
    foreach ($seen as $content) {
        foreach (['Zenaida', 'Villaflor', 'zenaida.private@example.test', $person->id] as $secret) {
            expect($content)->not->toContain($secret);
        }
    }
    // The manager sees what they typed, the role, the dates and that it is waiting.
    $row = waiting()[0];
    expect(array_keys($row))->toBe(['id', 'contact', 'member_role', 'clinic_location_id', 'status', 'invited_at', 'expires_at'])
        ->and($row['contact'])->toBe($person->mobile_e164)->and($row['status'])->toBe('WAITING')->and($row['member_role'])->toBe('CLINIC_STAFF');
    // Nothing is stored in a readable form.
    $stored = (array) DB::table('clinic_member_invitations')->sole();
    expect(json_encode($stored))->not->toContain($person->mobile_e164)->not->toContain($person->id);
});

it('answers the same for a known and an unknown address', function (string $field) {
    $person = stranger();
    $known = $field === 'email' ? $person->email : $person->mobile_e164;
    $unknown = $field === 'email' ? 'nobody.at.all@example.test' : '+639189999999';
    Queue::fake();
    $this->freezeSecond();
    $send = function (string $address) use ($field) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = invite_person([$field => $address]);
        DB::disableQueryLog();

        return [$response->status(), $response->json('data'), $response->json('message'), count(DB::getQueryLog())];
    };
    $send($field === 'email' ? 'warm.up@example.test' : '+639188888888');

    [$a, $b] = [$send($known), $send($unknown)];

    expect($b)->toBe($a)->and($a[0])->toBe(201);
    $rows = waiting();
    expect(collect($rows)->map(fn (array $r) => array_keys($r))->unique()->count())->toBe(1)
        ->and(collect($rows)->pluck('status')->unique()->all())->toBe(['WAITING']);
    Queue::assertPushed(NotifyClinicInvitee::class, 3);
    // A repeat is refused the same way for both.
    $repeat = fn (string $address) => invite_person([$field => $address])->assertStatus(422)->json('errors');
    expect($repeat($unknown))->toBe($repeat($known));
})->with(['email', 'mobile']);

it('tells the person in the app, shows clinic and role, and makes them a member only when they accept', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => strtoupper($person->email), 'member_role' => 'CLINIC_STAFF', 'clinic_location_id' => $this->locA])->assertCreated();

    $notice = DB::table('notifications')->where('notifiable_id', $person->id)->sole();
    expect($notice->type)->toBe('clinics.member_invited');
    $mine = invite_call('GET', 'me/clinic-invitations', $headers)->assertOk()->json('data');
    expect($mine)->toHaveCount(1)->and($mine[0]['clinic']['name'])->toBe('Santos Family Clinic')->and($mine[0]['location']['name'])->toBe('Main branch')
        ->and($mine[0]['member_role'])->toBe('CLINIC_STAFF')->and($mine[0]['status'])->toBe('PENDING');
    invite_call('GET', "clinics/{$this->clinic}/management", $headers)->assertStatus(403);

    invite_call('POST', "me/clinic-invitations/{$mine[0]['id']}/accept", $headers)->assertOk()->assertJsonPath('data.status', 'ACCEPTED');

    expect($person->refresh()->hasRole('CLINIC_STAFF'))->toBeTrue();
    $member = DB::table('clinic_members')->where('user_id', $person->id)->sole();
    expect($member->status)->toBe('ACTIVE')->and($member->clinic_location_id)->toBe($this->locA)->and($member->joined_at)->not->toBeNull();
    invite_call('GET', "clinics/{$this->clinic}/management", $headers)->assertOk();
    expect(waiting())->toBe([])->and(DB::table('clinic_member_invitations')->value('contact_encrypted'))->toBeNull();

    // A second accept changes nothing.
    invite_call('POST', "me/clinic-invitations/{$mine[0]['id']}/accept", $headers)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    invite_call('POST', "me/clinic-invitations/{$mine[0]['id']}/decline", $headers)->assertStatus(409);
    expect(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(1);
    // Now a member the manager already sees: inviting again is refused.
    invite_person(['email' => $person->email, 'clinic_location_id' => $this->locA])->assertStatus(422);

    $actions = DB::table('audit_logs')->where('action', 'like', 'clinic.member%')->get();
    expect($actions->pluck('action')->sort()->values()->all())->toBe(['clinic.member_added', 'clinic.member_invitation_accepted', 'clinic.member_invited'])
        ->and($actions->toJson())->not->toContain('zenaida');
});

it('gives no role when the person declines, and the clinic still sees only waiting', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $before = waiting();
    $id = $before[0]['id'];

    invite_call('POST', "me/clinic-invitations/{$id}/decline", $headers)->assertOk()->assertJsonPath('data.status', 'DECLINED');

    expect(waiting())->toBe($before)
        ->and(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toBe([])
        ->and($person->refresh()->getRoleNames()->all())->toBe(['PATIENT'])
        ->and(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(0);
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(409);
    // Indistinguishable from waiting: repeating is refused and withdrawing works, as for any waiting invitation.
    invite_person(['email' => $person->email])->assertStatus(422);
    invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $this->manager)->assertOk();
    expect(waiting())->toBe([]);
});

it('ends an invitation after 14 days, and the address can be invited again', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $row = waiting()[0];
    $id = $row['id'];
    expect(CarbonImmutable::parse($row['invited_at'])->addDays(14)->toIso8601ZuluString())->toBe($row['expires_at']);

    lapse_invitations();

    expect(waiting())->toBe([])->and(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toBe([]);
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(409);
    invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $this->manager)->assertStatus(409);
    $this->artisan('clinics:expire-member-invitations')->assertSuccessful();
    $row = DB::table('clinic_member_invitations')->sole();
    expect($row->status)->toBe('EXPIRED')->and($row->contact_encrypted)->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'clinic.member_invitation_expired')->value('actor_user_id'))->toBeNull();

    invite_person(['email' => $person->email])->assertCreated();
    expect(waiting())->toHaveCount(1);
});

it('invites again after expiry without waiting for the sweep', function () {
    invite_person(['email' => 'late@example.test'])->assertCreated();
    lapse_invitations();

    invite_person(['email' => 'late@example.test'])->assertCreated();

    expect(DB::table('clinic_member_invitations')->pluck('status')->sort()->values()->all())->toBe(['EXPIRED', 'PENDING']);
});

it('lets the clinic withdraw, after which nobody can accept', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];

    invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $this->manager)->assertOk()->assertJsonPath('data.status', 'WITHDRAWN');

    expect(waiting())->toBe([])->and(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toBe([]);
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(404);
    expect($person->refresh()->getRoleNames()->all())->toBe(['PATIENT']);
});

it('hides an invitation from everyone but the clinic and the addressed person', function () {
    $person = stranger();
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];
    [$other, , $otherManager] = clinic_with_manager('Reyes Clinic');

    invite_call('DELETE', "clinics/{$other}/member-invitations/{$id}", $otherManager)->assertStatus(404);
    invite_call('GET', "clinics/{$this->clinic}/member-invitations", $otherManager)->assertStatus(403);
    invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $otherManager)->assertStatus(403);
    expect(waiting($otherManager, $other))->toBe([]);

    $nosy = session_for(patient_account());
    expect(invite_call('GET', 'me/clinic-invitations', $nosy)->json('data'))->toBe([]);
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $nosy)->assertStatus(404);
    invite_call('POST', "me/clinic-invitations/{$id}/decline", $nosy)->assertStatus(404);
});

it('ignores an address the account has not verified', function () {
    $person = stranger();
    $person->forceFill(['mobile_verified_at' => null])->save();
    invite_person(['mobile' => $person->mobile_e164])->assertCreated();

    expect(invite_call('GET', 'me/clinic-invitations', session_for($person->refresh()))->json('data'))->toBe([])
        ->and(DB::table('notifications')->where('notifiable_id', $person->id)->count())->toBe(0);
});

it('refuses clinic staff', function () {
    [, $staff] = clinic_member($this->clinic, Role::ClinicStaff);
    invite_person(['email' => 'x@example.test'])->assertCreated();
    $id = waiting()[0]['id'];

    invite_person(['email' => 'y@example.test'], $staff)->assertStatus(403);
    invite_call('GET', "clinics/{$this->clinic}/member-invitations", $staff)->assertStatus(403);
    invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $staff)->assertStatus(403);
});

it('keeps a location-restricted manager to their own location', function () {
    $locB = add_location($this->clinic, $this->manager, 'Branch B');
    [, $managerA] = clinic_member($this->clinic, Role::ClinicManager, $this->locA);
    invite_person(['email' => 'wide@example.test'])->assertCreated();
    invite_person(['email' => 'b@example.test', 'clinic_location_id' => $locB])->assertCreated();
    invite_person(['email' => 'a@example.test', 'clinic_location_id' => $this->locA], $managerA)->assertCreated();

    expect(collect(waiting($managerA))->pluck('contact')->all())->toBe(['a@example.test']);
    foreach (collect(waiting())->where('contact', '!=', 'a@example.test') as $row) {
        invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$row['id']}", $managerA)->assertStatus(403);
    }
});

it('refuses an invitation whose sender may no longer manage staff', function () {
    [$second, $secondHeaders] = clinic_member($this->clinic, Role::ClinicManager);
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email, 'member_role' => 'CLINIC_MANAGER'], $secondHeaders)->assertCreated();
    $id = waiting()[0]['id'];
    DB::table('clinic_members')->where('user_id', $second->id)->update(['status' => 'REMOVED', 'removed_at' => now()]);

    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(409);

    expect($person->refresh()->getRoleNames()->all())->toBe(['PATIENT']);
});

it('changes nothing for platform staff until they accept', function () {
    $officer = stranger(Role::FinanceOfficer);
    invite_person(['email' => $officer->email])->assertCreated();

    expect($officer->refresh()->hasRole('CLINIC_STAFF'))->toBeFalse()
        ->and(DB::table('clinic_members')->where('user_id', $officer->id)->count())->toBe(0);
});

it('lists many waiting invitations with the same number of queries as one', function () {
    invite_person(['email' => 'one@example.test'])->assertCreated();
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        waiting();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $this->freezeSecond();
    $count();
    $one = $count();
    foreach (range(1, 4) as $i) {
        invite_person(['email' => "more{$i}@example.test", 'clinic_location_id' => $this->locA])->assertCreated();
    }

    expect($count())->toBe($one);
});

/* Review of HAG-125 (docs/recaps/phase-6/review-invite.md, part A). */

/** Invites by email (and clinic-wide) and by mobile or branch, has the person accept the first, then the manager removes them. */
function remove_after_accepting(User $person, array $headers, array $second): string
{
    invite_person(['email' => $person->email, 'clinic_location_id' => test()->locA])->assertCreated();
    $first = waiting()[0]['id'];
    invite_person($second)->assertCreated();
    $open = collect(waiting())->firstWhere('id', '!=', $first)['id'];
    invite_call('POST', "me/clinic-invitations/{$first}/accept", $headers)->assertOk();
    $member = DB::table('clinic_members')->where('user_id', $person->id)->value('id');
    invite_call('DELETE', 'clinics/'.test()->clinic."/members/{$member}", test()->manager)->assertOk();

    return $open;
}

it('M-1: does not let a removed member back in through an older open invitation', function (string $form) {
    $person = stranger();
    $headers = session_for($person);
    $open = remove_after_accepting($person, $headers, $form === 'scope' ? ['email' => $person->email] : ['mobile' => $person->mobile_e164]);

    invite_call('POST', "me/clinic-invitations/{$open}/accept", $headers)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

    expect(DB::table('clinic_members')->where('user_id', $person->id)->where('status', 'ACTIVE')->count())->toBe(0)
        ->and($person->refresh()->getRoleNames()->all())->toBe(['PATIENT']);
    invite_call('GET', "clinics/{$this->clinic}/management", $headers)->assertStatus(403);
})->with(['scope', 'mobile']);

it('M-1: accepts an invitation sent after the removal', function () {
    $person = stranger();
    $headers = session_for($person);
    remove_after_accepting($person, $headers, ['mobile' => $person->mobile_e164]);
    // The removal lies before the new invitation (moving the clock would end the sessions).
    DB::table('clinic_members')->where('user_id', $person->id)->update(['removed_at' => now()->subMinute()]);

    invite_person(['email' => $person->email])->assertCreated();
    $id = invite_call('GET', 'me/clinic-invitations', $headers)->json('data.0.id');
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertOk();

    invite_call('GET', "clinics/{$this->clinic}/management", $headers)->assertOk();
});

it('m-2: keeps no address hash once an invitation is closed', function (string $end) {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];

    if ($end === 'accept') {
        invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertOk();
    } elseif ($end === 'withdraw') {
        invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $this->manager)->assertOk();
    } else {
        lapse_invitations();
        $this->artisan('clinics:expire-member-invitations')->assertSuccessful();
    }

    $row = DB::table('clinic_member_invitations')->sole();
    expect($row->contact_hash)->toBeNull()->and($row->contact_encrypted)->toBeNull();
    // An accepted one is still the person's (409); the others can no longer be told from anyone else's (404).
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus($end === 'accept' ? 409 : 404);
    expect(fn () => DB::table('clinic_member_invitations')->update(['contact_hash' => str_repeat('a', 64)]))->toThrow(QueryException::class);
})->with(['accept', 'withdraw', 'expire']);

it('m-3: sends one notice per clinic and address in 14 days, however often the clinic invites', function () {
    $person = stranger();
    $headers = session_for($person);
    $notices = fn () => DB::table('notifications')->where('notifiable_id', $person->id)->count();
    foreach (range(1, 3) as $round) {
        invite_person(['email' => $person->email])->assertCreated();
        $id = waiting()[0]['id'];
        invite_call('POST', "me/clinic-invitations/{$id}/decline", $headers)->assertOk();
        invite_call('DELETE', "clinics/{$this->clinic}/member-invitations/{$id}", $this->manager)->assertOk();
    }
    invite_person(['email' => $person->email, 'clinic_location_id' => $this->locA])->assertCreated();

    expect($notices())->toBe(1)->and(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toHaveCount(1);

    // Another clinic is not silenced, and the mark runs out by itself.
    [$other, , $otherManager] = clinic_with_manager('Reyes Clinic');
    invite_person(['email' => $person->email], $otherManager, $other)->assertCreated();
    expect($notices())->toBe(2);
    $latest = DB::table('clinic_member_invitations')->where('clinic_id', $this->clinic)->where('status', 'PENDING')->value('id');
    $this->travel(MemberInvitations::LIFETIME_DAYS)->days();
    DB::table('clinic_member_invitations')->update(['expires_at' => now()->addDay()]);
    app()->call([new NotifyClinicInvitee($latest), 'handle']);
    expect($notices())->toBe(3);
});

it('n-1: leaves out an invitation of a deleted clinic', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];
    DB::table('clinics')->where('id', $this->clinic)->update(['deleted_at' => now()]);

    invite_call('GET', 'me/clinic-invitations', $headers)->assertOk()->assertJsonPath('meta.total', 0);
    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(404);
});

it('n-2: hides an invitation whose sender lost access, and lets the clinic invite again', function () {
    [$second, $secondHeaders] = clinic_member($this->clinic, Role::ClinicManager);
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email], $secondHeaders)->assertCreated();
    DB::table('clinic_members')->where('user_id', $second->id)->update(['status' => 'REMOVED', 'removed_at' => now()]);

    invite_call('GET', 'me/clinic-invitations', $headers)->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);

    invite_person(['email' => $person->email])->assertCreated();
    expect(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toHaveCount(1)
        ->and(waiting())->toHaveCount(1)
        ->and(DB::table('clinic_member_invitations')->pluck('status')->sort()->values()->all())->toBe(['EXPIRED', 'PENDING']);
});

it('n-3: checks the address the account has when it accepts, not the one it had when the request began', function () {
    $person = stranger();
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];
    DB::table('users')->where('id', $person->id)->update(['email' => 'moved@example.test']);

    expect(fn () => app(MemberInvitations::class)->accept($id, $person))->toThrow(InvalidInvitationState::class);
    expect(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(0);
});

it('n-4: answers with the role the person really has', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $first = waiting()[0]['id'];
    invite_person(['mobile' => $person->mobile_e164, 'member_role' => 'CLINIC_MANAGER'])->assertCreated();
    $second = collect(waiting())->firstWhere('id', '!=', $first)['id'];
    invite_call('POST', "me/clinic-invitations/{$first}/accept", $headers)->assertOk();

    invite_call('POST', "me/clinic-invitations/{$second}/accept", $headers)->assertOk()->assertJsonPath('data.member_role', 'CLINIC_STAFF');

    expect($person->refresh()->hasRole('CLINIC_MANAGER'))->toBeFalse();
});

it('n-6: refuses to let a person accept their own invitation', function () {
    $sender = User::findOrFail(DB::table('clinic_members')->where('clinic_id', $this->clinic)->value('user_id'));
    $sender->forceFill(['email_verified_at' => now()])->save();
    $invitation = app(MemberInvitations::class)->invite($this->clinic, $this->locA, Role::ClinicStaff, 'EMAIL', mb_strtolower($sender->email), $sender);

    invite_call('POST', "me/clinic-invitations/{$invitation->id}/accept", $this->manager)->assertStatus(409);
});

it('n-6: no longer finds an invitation after the address changed', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email])->assertCreated();
    $id = waiting()[0]['id'];
    $person->forceFill(['email' => 'moved@example.test'])->save();

    invite_call('POST', "me/clinic-invitations/{$id}/accept", $headers)->assertStatus(404);
});

it('lists many of a person\'s invitations with the same number of queries as one', function () {
    $person = stranger();
    $headers = session_for($person);
    invite_person(['email' => $person->email, 'clinic_location_id' => $this->locA])->assertCreated();
    $count = function () use ($headers): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        invite_call('GET', 'me/clinic-invitations', $headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $this->freezeSecond();
    $count();
    $one = $count();
    foreach (['Reyes Clinic', 'Cruz Clinic', 'Lim Clinic'] as $name) {
        [$clinic, $location, $manager] = clinic_with_manager($name);
        invite_person(['email' => $person->email, 'clinic_location_id' => $location], $manager, $clinic)->assertCreated();
    }

    expect(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toHaveCount(4)->and($count())->toBe($one);
});

/* Review of the invitation screens (docs/recaps/phase-6/review-invscreens.md, A-1 to A-4 and B-5). */

it('A-1: leaves an invitation blocked by a removal out of the person\'s list, and the clinic\'s answers stay the same', function () {
    $person = stranger();
    $headers = session_for($person);
    $open = remove_after_accepting($person, $headers, ['mobile' => $person->mobile_e164]);

    invite_call('GET', 'me/clinic-invitations', $headers)->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
    invite_call('POST', "me/clinic-invitations/{$open}/accept", $headers)->assertStatus(409);
    // The clinic sees it waiting and may not invite the address again, as for any open invitation.
    expect(collect(waiting())->pluck('id')->all())->toBe([$open]);
    invite_person(['mobile' => $person->mobile_e164])->assertStatus(422);

    // An invitation of another clinic is not affected.
    [$other, , $otherManager] = clinic_with_manager('Reyes Clinic');
    invite_person(['email' => $person->email], $otherManager, $other)->assertCreated();
    expect(invite_call('GET', 'me/clinic-invitations', $headers)->json('data'))->toHaveCount(1);
});

it('A-2: notifies again after the person accepted, was removed and is invited once more', function (string $field) {
    $person = stranger();
    $headers = session_for($person);
    $address = fn (string $f) => [$f => $f === 'email' ? $person->email : $person->mobile_e164];
    $notices = fn () => DB::table('notifications')->where('notifiable_id', $person->id)->count();
    remove_after_accepting($person, $headers, $address('mobile'));
    // The removal lies before the new invitation (moving the clock would end the sessions).
    DB::table('clinic_members')->where('user_id', $person->id)->update(['removed_at' => now()->subMinute()]);
    $before = $notices();
    DB::table('clinic_member_invitations')->where('status', 'PENDING')->update(['expires_at' => now()]);

    invite_person($address($field))->assertCreated();

    expect($notices())->toBe($before + 1);
})->with(['email', 'mobile']);

it('A-3: marks an address as noticed only once the notice is stored', function () {
    $person = stranger();
    $mark = 'clinic-invite:noticed:'.Fingerprint::of('clinic-invite-notice:'.$this->clinic.':EMAIL:'.$person->email);
    $atInsert = [];
    DB::listen(function (QueryExecuted $query) use (&$atInsert, $mark) {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            $atInsert[] = Cache::has($mark);
        }
    });

    invite_person(['email' => $person->email])->assertCreated();

    expect($atInsert)->toBe([false])->and(Cache::has($mark))->toBeTrue();
});

it('A-4: writes no second removal when the member was removed while this one waited for the lock', function () {
    [$member] = clinic_member($this->clinic, Role::ClinicStaff);
    $id = (string) DB::table('clinic_members')->where('user_id', $member->id)->value('id');
    $removed = false;
    // Stands in for a removal that committed while this request waited for the user's lock.
    DB::listen(function (QueryExecuted $query) use (&$removed, $id) {
        if (! $removed && str_contains($query->sql, 'for no key update')) {
            $removed = true;
            DB::table('clinic_members')->where('id', $id)->update(['status' => 'REMOVED', 'removed_at' => now()]);
        }
    });

    invite_call('DELETE', "clinics/{$this->clinic}/members/{$id}", $this->manager)->assertStatus(404);

    expect($removed)->toBeTrue()->and(DB::table('audit_logs')->where('action', 'clinic.member_removed')->count())->toBe(0);
});

it('B-5: writes a notice that is right on the phone and on the website', function () {
    $person = stranger();
    invite_person(['email' => $person->email])->assertCreated();

    expect(json_decode(DB::table('notifications')->where('notifiable_id', $person->id)->value('data'), true)['body'])
        ->toBe('A clinic invited you to join its team on MediConnect. Open Clinic invitations to accept or decline.');
});
