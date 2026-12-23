<?php

use App\Modules\Authentication\Contracts\ResetsMfa;
use App\Modules\Authentication\Services\MfaService;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Services\RoleGrantRequests;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/* 6P-4: staff two-step reset and new recovery codes on real parallel database sessions. */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    fake_messages();
    $this->a = account(Role::SuperAdmin);
    $this->b = account(Role::SuperAdmin);
    $this->c = account(Role::SuperAdmin);
    $this->enrolled = function (Role $role) {
        $user = account($role);
        DB::table('mfa_factors')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user->id, 'factor_type' => 'TOTP', 'secret_encrypted' => encrypt('JBSWY3DPEHPK3PXP', false),
            'recovery_codes_hashed' => json_encode([Hash::make('aaaaa-bbbbb')]), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    };
});

afterEach(fn () => fresh_test_database());

it('resets once when two SUPER_ADMINs reset the same account at the same moment', function () {
    $target = ($this->enrolled)(Role::Admin);
    $reset = fn ($who) => function () use ($who, $target) {
        app(RoleGrantRequests::class)->resetMfa($who, $target->id, 'Lost the phone');

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$reset($this->a), $reset($this->b)]));
    sort($outcomes);

    expect($outcomes)->toBe([RoleGrantRefused::class, 'ok'])->and(DB::table('audit_logs')->where('action', 'user.mfa_reset')->count())->toBe(1);
});

it('resets once when two SUPER_ADMINs approve the same reset at the same moment', function () {
    $target = ($this->enrolled)(Role::FinanceOfficer);
    $id = app(RoleGrantRequests::class)->resetMfa($this->a, $target->id, 'Lost the phone')->id;
    $approve = fn ($who) => function () use ($who, $id) {
        app(RoleGrantRequests::class)->approve($id, $who, null);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$approve($this->b), $approve($this->c)]));
    sort($outcomes);

    expect($outcomes)->toBe([RoleGrantRefused::class, 'ok'])->and(DB::table('audit_logs')->where('action', 'user.mfa_reset')->count())->toBe(1)
        ->and(app(ResetsMfa::class)->isEnrolled($target))->toBeFalse();
});

it('never leaves a usable code or factor when a reset meets new codes or a recovery sign-in', function (string $other) {
    $target = ($this->enrolled)(Role::Admin);
    $a = $this->a;

    wi_race([
        function () use ($a, $target) {
            app(RoleGrantRequests::class)->resetMfa($a, $target->id, 'Lost the phone');

            return true;
        },
        function () use ($target, $other) {
            $mfa = app(MfaService::class);

            return $other === 'codes' ? $mfa->regenerateRecoveryCodes($target) !== [] : $mfa->verify($target, null, 'aaaaa-bbbbb');
        },
    ]);

    expect(DB::table('mfa_factors')->where('user_id', $target->id)->first(['confirmed_at', 'recovery_codes_hashed']))->toEqual((object) ['confirmed_at' => null, 'recovery_codes_hashed' => null]);
})->with(['codes', 'sign-in']);
