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

it('migrates down and up again, leaving members untouched', function () {
    [$manager] = invitation_race_world();
    $path = 'database/migrations/2027_01_10_060000_create_clinic_member_invitations.php';

    Artisan::call('migrate:rollback', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    expect(Schema::hasTable('clinic_member_invitations'))->toBeFalse()
        ->and(DB::table('clinic_members')->where('user_id', $manager->id)->value('status'))->toBe('ACTIVE');
    Artisan::call('migrate', ['--database' => 'pgsql_owner', '--path' => $path, '--force' => true]);
    expect(Schema::hasTable('clinic_member_invitations'))->toBeTrue();
});
