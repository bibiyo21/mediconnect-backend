<?php

use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;

/* users.view is G or AC (rbac-permissions.md §5, footnote 1). The platform-wide account reads need it at G. */

beforeEach(fn () => $this->seed(RbacSeeder::class));

const PLATFORM_READS = ['admin/users', 'admin/users/{user}', 'admin/overview'];

it('does not let a clinic manager read the platform\'s accounts', function (string $path) {
    [, , $manager] = clinic_with_manager();
    $patient = patient_account(); // no tie to the manager's clinic

    hmo_call('GET', str_replace('{user}', $patient->id, $path), $manager)->assertForbidden();
})->with(PLATFORM_READS);

it('does not let a clinic manager read an administrator\'s account', function () {
    [, , $manager] = clinic_with_manager();
    [$admin] = admin_session();

    hmo_call('GET', "admin/users/{$admin->id}", $manager)->assertForbidden();
});

it('lets every role holding users.view platform-wide read them', function (Role $role) {
    [, $headers] = admin_session($role, stepUp: false);
    $patient = patient_account();

    foreach (PLATFORM_READS as $path) {
        hmo_call('GET', str_replace('{user}', $patient->id, $path), $headers)->assertOk();
    }
})->with([Role::SuperAdmin, Role::Admin, Role::MedicalAdmin, Role::FinanceOfficer, Role::SupportAgent, Role::Moderator]);

it('lets an administrator who also manages a clinic read them', function () {
    [$clinic] = clinic_with_manager();
    [$admin, $headers] = admin_session();
    app(AssignsRoles::class)->assign($admin, Role::ClinicManager);
    DB::table('clinic_members')->insert(['id' => (string) Str::uuid7(), 'clinic_id' => $clinic, 'user_id' => $admin->id, 'member_role' => 'CLINIC_MANAGER', 'status' => 'ACTIVE', 'joined_at' => now()]);

    foreach (PLATFORM_READS as $path) {
        hmo_call('GET', str_replace('{user}', $admin->id, $path), $headers)->assertOk();
    }
});

it('refuses when the matrix scope is missing or unknown', function (?string $scope) {
    [, $headers] = admin_session(stepUp: false);
    config(['rbac.grants.ADMIN' => array_filter(['users.view' => $scope] + (array) config('rbac.grants.ADMIN'))]);

    hmo_call('GET', 'admin/users', $headers)->assertForbidden();
})->with(['missing' => [null], 'unknown' => ['ZZ']]);

it('keeps a clinic manager\'s own staff list working', function () {
    [$clinic, , $manager] = clinic_with_manager();
    [$staff] = clinic_member($clinic, Role::ClinicStaff);

    hmo_call('GET', 'me/clinics', $manager)->assertOk();
    hmo_call('GET', "clinics/{$clinic}/management", $manager)->assertOk()->assertJsonFragment(['user_id' => $staff->id]);
    hmo_call('POST', "clinics/{$clinic}/members", $manager, ['email' => account()->email, 'member_role' => 'CLINIC_STAFF'])->assertSuccessful();
});
