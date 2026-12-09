<?php

use App\Modules\Rbac\Enums\Role as RoleName;
use App\Modules\Rbac\Exceptions\RoleCombinationNotAllowed;
use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Services\RoleAssignment;
use App\Modules\Users\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

beforeEach(fn () => $this->seed(RbacSeeder::class));

it('rejects combining the grant reviewer with a grant requester (D-32)', function (RoleName $first, RoleName $second) {
    $user = User::factory()->create();
    $roles = app(RoleAssignment::class);
    $roles->assignApproved($user, $first);

    expect(fn () => $roles->assignApproved($user, $second))->toThrow(RoleCombinationNotAllowed::class)
        ->and($user->refresh()->getRoleNames()->all())->toBe([$first->value]);
})->with([
    [RoleName::Admin, RoleName::SuperAdmin],
    [RoleName::SuperAdmin, RoleName::Admin],
    [RoleName::Admin, RoleName::MedicalAdmin],
    [RoleName::MedicalAdmin, RoleName::Admin],
    'SUPER_ADMIN then FINANCE_OFFICER (M-2)' => [RoleName::SuperAdmin, RoleName::FinanceOfficer],
    'FINANCE_OFFICER then SUPER_ADMIN (M-2)' => [RoleName::FinanceOfficer, RoleName::SuperAdmin],
]);

it('allows roles that are not in conflict, including several at once (§4.2)', function () {
    $user = User::factory()->create();
    $roles = app(RoleAssignment::class);

    foreach ([RoleName::Doctor, RoleName::Patient, RoleName::ClinicManager, RoleName::MedicalAdmin, RoleName::SuperAdmin] as $role) {
        $roles->assignApproved($user, $role);
    }

    expect($user->refresh()->getRoleNames()->sort()->values()->all())
        ->toBe(['CLINIC_MANAGER', 'DOCTOR', 'MEDICAL_ADMIN', 'PATIENT', 'SUPER_ADMIN']);
});

it('blocks the combination in the database even when the service is bypassed', function () {
    $user = User::factory()->create();
    $user->assignRole('SUPER_ADMIN');

    $insert = fn () => DB::transaction(fn () => DB::table('model_has_roles')->insert([
        'role_id' => Role::findByName('ADMIN')->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
    ]));

    expect($insert)->toThrow(QueryException::class, 'role_combination_not_allowed');
});

it('blocks SUPER_ADMIN with FINANCE_OFFICER in the database, both ways (sec-financegrant M-2)', function (string $held, string $added) {
    $user = User::factory()->create();
    $user->assignRole($held);

    $insert = fn () => DB::transaction(fn () => DB::table('model_has_roles')->insert([
        'role_id' => Role::findByName($added)->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
    ]));

    expect($insert)->toThrow(QueryException::class, 'role_combination_not_allowed');
})->with([['SUPER_ADMIN', 'FINANCE_OFFICER'], ['FINANCE_OFFICER', 'SUPER_ADMIN']]);

it('refuses gated roles through assign() and revoke(): only the approval path and the bootstrap command change them (sec-financegrant L-4)', function () {
    $user = User::factory()->create();
    $roles = app(RoleAssignment::class);

    foreach ([RoleName::SuperAdmin, RoleName::FinanceOfficer] as $gated) {
        expect(fn () => $roles->assign($user, $gated))->toThrow(RoleGrantRefused::class);
    }
    $roles->assignApproved($user, RoleName::SuperAdmin);
    expect(fn () => $roles->revoke($user, RoleName::SuperAdmin))->toThrow(RoleGrantRefused::class)
        ->and($user->refresh()->getRoleNames()->all())->toBe(['SUPER_ADMIN'])
        ->and(DB::table('audit_logs')->where('action', 'rbac.role_assigned')->count())->toBe(1);

    $finance = User::factory()->create();
    $roles->assignApproved($finance, RoleName::FinanceOfficer);
    $roles->revoke($finance, RoleName::FinanceOfficer); // removing FINANCE_OFFICER stays one step
    expect($finance->refresh()->getRoleNames()->all())->toBe([]);
});

it('renders the domain error as a 422 with a field message', function () {
    $error = RoleCombinationNotAllowed::between(RoleName::Admin, RoleName::SuperAdmin);

    expect($error->errorCode()->httpStatus())->toBe(422)
        ->and($error->errors())->toBe(['role' => ['The ADMIN role cannot be combined with SUPER_ADMIN.']]);
});
