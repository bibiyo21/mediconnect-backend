<?php

use App\Modules\Clinics\Exceptions\InvalidInvitationState;
use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/* HAG-125: accepting and withdrawing a clinic invitation on real parallel sessions, and the migration both ways. */

beforeEach(function () {
    fresh_test_database();
    Queue::fake();
    $this->seed(RbacSeeder::class);
});

afterEach(fn () => fresh_test_database());

/** @return array{0: User, 1: User, 2: string, 3: ClinicMemberInvitation} manager, invited person, clinic id, invitation */
function invitation_race_world(): array
{
    $now = now();
    $organization = (string) Str::uuid7();
    $clinic = (string) Str::uuid7();
    DB::table('organizations')->insert(['id' => $organization, 'name' => 'Race Group', 'organization_type' => 'CLINIC_GROUP', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('clinics')->insert(['id' => $clinic, 'organization_id' => $organization, 'name' => 'Race Clinic', 'slug' => 'race-clinic', 'created_at' => $now, 'updated_at' => $now]);
    $manager = account(Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'user_id' => $manager->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => $now]);
    $person = account(Role::Patient);
    app(MemberInvitations::class)->invite($clinic, null, Role::ClinicStaff, 'EMAIL', $person->email, $manager);

    return [$manager, $person, $clinic, ClinicMemberInvitation::query()->sole()];
}

it('has one outcome when accept and withdraw arrive at once', function () {
    foreach (range(1, 5) as $round) {
        fresh_test_database();
        $this->seed(RbacSeeder::class);
        [, $person, , $invitation] = invitation_race_world();

        $outcomes = wi_outcomes(wi_race([
            fn () => app(MemberInvitations::class)->accept($invitation->id, $person)->status,
            fn () => app(MemberInvitations::class)->withdraw(ClinicMemberInvitation::findOrFail($invitation->id))->status,
        ]));

        $status = DB::table('clinic_member_invitations')->value('status');
        $members = DB::table('clinic_members')->where('user_id', $person->id)->count();
        $roles = User::findOrFail($person->id)->hasRole('CLINIC_STAFF');
        expect(array_count_values($outcomes))->toEqual(['ok' => 1, InvalidInvitationState::class => 1])
            ->and([$status, $members, $roles])->toBe($outcomes[0] === 'ok' ? ['ACCEPTED', 1, true] : ['WITHDRAWN', 0, false]);
    }
});

it('adds one membership when the same invitation is accepted twice at once', function () {
    [, $person, , $invitation] = invitation_race_world();
    $job = fn () => app(MemberInvitations::class)->accept($invitation->id, $person)->status;

    $outcomes = wi_outcomes(wi_race([$job, $job]));

    expect(array_count_values($outcomes))->toEqual(['ok' => 1, InvalidInvitationState::class => 1])
        ->and(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(1);
});

/**
 * Runs $first and $second on two sessions, in that order for certain, with their transactions overlapping. $first stops right after its
 * write that starts with $write, still inside its transaction, and only then lets $second start; it goes on when $second is waiting for one
 * of its locks, or has finished without needing one. Real signals throughout, so a slow machine cannot swap the two.
 *
 * @return list<array<string, mixed>>
 */
function run_overlapped(string $write, Closure $first, Closure $second): array
{
    [$start, $started] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    [$finish, $finished] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    return wi_race([
        function () use ($write, $first, $start, $finished) {
            $reached = false;
            DB::listen(function ($query) use (&$reached, $write, $start, $finished) {
                if ($reached || ! str_starts_with($query->sql, $write)) {
                    return;
                }
                $reached = true;
                fwrite($start, 'g');
                stream_set_blocking($finished, false);
                for ($until = microtime(true) + 30; microtime(true) < $until; usleep(20_000)) {
                    // A session that waits for this one's locks, asked on this very connection.
                    $blocked = DB::selectOne('SELECT count(*) AS n FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid))');
                    if ((int) $blocked->n > 0 || fread($finished, 1) === 'd') {
                        return;
                    }
                }
                throw new RuntimeException('The second session neither waited for the first nor finished.');
            });
            $result = $first();

            return $reached ? $result : throw new RuntimeException('The first session never made its write.');
        },
        function () use ($second, $started, $finish) {
            stream_set_timeout($started, 30);
            if (fread($started, 1) !== 'g') {
                throw new RuntimeException('The first session never reached its write.');
            }
            try {
                return $second();
            } finally {
                fwrite($finish, 'd');
            }
        },
    ]);
}

/** The manager removes a member through the real route. */
function remove_member(User $manager, string $clinic, string $memberId): int
{
    return test()->deleteJson("/api/v1/clinics/{$clinic}/members/{$memberId}", [], session_for($manager))->status();
}

/** A member of the clinic with a second invitation to it, waiting at their mobile number. @return array{0: User, 1: User, 2: string, 3: string, 4: string} */
function member_invited_again(): array
{
    [$manager, $person, $clinic, $first] = invitation_race_world();
    $person->forceFill(['mobile_e164' => '+639171234567', 'mobile_verified_at' => now()])->save();
    app(MemberInvitations::class)->invite($clinic, null, Role::ClinicManager, 'MOBILE', '+639171234567', $manager);
    $second = ClinicMemberInvitation::where('contact_type', 'MOBILE')->sole();
    app(MemberInvitations::class)->accept($first->id, $person);

    return [$manager, $person, $clinic, (string) DB::table('clinic_members')->where('user_id', $person->id)->value('id'), $second->id];
}

/** Removed, and nothing left of the membership: no active row, no clinic role. */
function expect_removed(User $person): void
{
    expect(DB::table('clinic_members')->where('user_id', $person->id)->where('status', 'ACTIVE')->count())->toBe(0)
        ->and(User::findOrFail($person->id)->getRoleNames()->all())->toBe(['PATIENT']);
}

it('M-1: does not let an accept that arrives during the removal bring the member back', function () {
    [$manager, $person, $clinic, $member, $second] = member_invited_again();

    $results = run_overlapped('update "clinic_members"',
        fn () => remove_member($manager, $clinic, $member),
        fn () => app(MemberInvitations::class)->accept($second, $person)->status,
    );

    expect(wi_outcomes($results))->toBe(['ok', InvalidInvitationState::class])->and($results[0]['ok'])->toBe(200);
    expect_removed($person);
});

it('M-1: removes the member when the removal arrives during the accept', function () {
    [$manager, $person, $clinic, $member, $second] = member_invited_again();

    $results = run_overlapped('update "clinic_member_invitations"',
        fn () => app(MemberInvitations::class)->accept($second, $person)->status,
        fn () => remove_member($manager, $clinic, $member),
    );

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])->and($results[1]['ok'])->toBe(200);
    expect_removed($person);
});

/** A member of one clinic with an invitation to another. @return array{0: User, 1: User, 2: string, 3: string, 4: string, 5: string} */
function member_invited_elsewhere(): array
{
    [$manager, $person, $clinic, $first] = invitation_race_world();
    app(MemberInvitations::class)->accept($first->id, $person);
    $member = (string) DB::table('clinic_members')->where('user_id', $person->id)->value('id');
    $now = now();
    $other = (string) Str::uuid7();
    DB::table('clinics')->insert(['id' => $other, 'organization_id' => DB::table('organizations')->value('id'), 'name' => 'Second Clinic', 'slug' => 'second-clinic', 'created_at' => $now, 'updated_at' => $now]);
    $otherManager = account(Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $other, 'user_id' => $otherManager->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => $now]);
    $second = app(MemberInvitations::class)->invite($other, null, Role::ClinicStaff, 'EMAIL', $person->email, $otherManager);

    return [$manager, $person, $clinic, $member, $other, $second->id];
}

/** The member of the other clinic only, still with the role that membership needs. */
function expect_member_of(User $person, string $clinic): void
{
    expect(DB::table('clinic_members')->where('user_id', $person->id)->where('status', 'ACTIVE')->pluck('clinic_id')->all())->toBe([$clinic])
        ->and(User::findOrFail($person->id)->hasRole('CLINIC_STAFF'))->toBeTrue();
}

it('m-1: keeps the role when a removal at one clinic arrives during an accept at another', function () {
    [$manager, $person, $clinic, $member, $other, $second] = member_invited_elsewhere();

    $results = run_overlapped('insert into "clinic_members"',
        fn () => app(MemberInvitations::class)->accept($second, $person)->status,
        fn () => remove_member($manager, $clinic, $member),
    );

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])->and($results[1]['ok'])->toBe(200);
    expect_member_of($person, $other);
});

it('m-1: keeps the role when an accept at another clinic arrives during the removal', function () {
    [$manager, $person, $clinic, $member, $other, $second] = member_invited_elsewhere();

    $results = run_overlapped('update "clinic_members"',
        fn () => remove_member($manager, $clinic, $member),
        fn () => app(MemberInvitations::class)->accept($second, $person)->status,
    );

    expect(wi_outcomes($results))->toBe(['ok', 'ok'])->and($results[0]['ok'])->toBe(200);
    expect_member_of($person, $other);
});

it('n-6: stores one waiting invitation when the same address is invited twice at once', function () {
    [$manager, , $clinic] = invitation_race_world();
    $job = fn () => app(MemberInvitations::class)->invite($clinic, null, Role::ClinicStaff, 'EMAIL', 'twice@example.test', $manager)->id;

    $outcomes = wi_outcomes(wi_race([$job, $job]));

    expect(array_count_values($outcomes))->toEqual(['ok' => 1, ValidationException::class => 1])
        ->and(DB::table('clinic_member_invitations')->where('status', 'PENDING')->count())->toBe(2); // this one and the world's
});

it('n-6: ends withdrawn when decline and withdraw arrive at once', function () {
    [, $person, , $invitation] = invitation_race_world();

    $outcomes = wi_outcomes(wi_race([
        fn () => app(MemberInvitations::class)->decline($invitation->id, $person)->status,
        fn () => app(MemberInvitations::class)->withdraw(ClinicMemberInvitation::findOrFail($invitation->id))->status,
    ]));

    // Withdraw always works (a declined invitation still looks waiting); decline only when it came first.
    expect($outcomes[1])->toBe('ok')->and($outcomes[0])->toBeIn(['ok', InvalidInvitationState::class])
        ->and(DB::table('clinic_member_invitations')->value('status'))->toBe('WITHDRAWN')
        ->and(DB::table('clinic_members')->where('user_id', $person->id)->count())->toBe(0);
});

it('erases the hash of rows closed before the new migration, and rolls it back', function () {
    [, , , $invitation] = invitation_race_world();
    $path = 'database/migrations/2027_01_11_060000_erase_the_address_hash_of_closed_invitations.php';
    $migrate = fn (string $command) => Artisan::call($command, ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    app(MemberInvitations::class)->withdraw($invitation);

    $migrate('migrate:rollback');
    // As the old code left it: a closed row that kept its hash.
    DB::table('clinic_member_invitations')->update(['contact_hash' => str_repeat('a', 64)]);
    $migrate('migrate');

    expect(DB::table('clinic_member_invitations')->value('contact_hash'))->toBeNull();
    $migrate('migrate:rollback');
    expect(DB::table('clinic_member_invitations')->value('contact_hash'))->toBe(str_repeat('0', 64));
    $migrate('migrate');
});

it('migrates down and up again, leaving members untouched', function () {
    [$manager] = invitation_race_world();
    $path = 'database/migrations/2027_01_10_060000_create_clinic_member_invitations.php';

    Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    expect(Schema::hasTable('clinic_member_invitations'))->toBeFalse()
        ->and(DB::table('clinic_members')->where('user_id', $manager->id)->value('status'))->toBe('ACTIVE');
    Artisan::call('migrate', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    expect(Schema::hasTable('clinic_member_invitations'))->toBeTrue();
});
