<?php

use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Services\HmoMemberships;
use App\Modules\Hmo\Services\HmoMerger;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Rbac\Enums\Role;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;

/* Scenario 7 (duplicate submissions) and scenario 8 (simultaneous merges) on real parallel sessions with committed data (CLAUDE.md §28.4). */

beforeEach(function () {
    fresh_test_database();
    $this->seed(RbacSeeder::class);
});

afterEach(fn () => fresh_test_database());

it('makes one submission when several patients send the same name at the same moment', function () {
    $jobs = [];
    foreach (['Mabuhay Sample Care', 'MABUHAY SAMPLE CARE INC', 'mabuhay sample-care', 'Mabuhay Sample Care Corp'] as $name) {
        $user = patient_account();
        $jobs[] = fn () => app(HmoSubmissions::class)->submit($user, $name)['created'];
    }

    $results = wi_race($jobs);

    expect(wi_outcomes($results))->toBe(['ok', 'ok', 'ok', 'ok'])
        ->and(array_sum(array_map(fn ($r) => (int) $r['ok'], $results)))->toBe(1)
        ->and(DB::table('hmo_submissions')->count())->toBe(1)
        ->and((int) DB::table('hmo_submissions')->value('submitter_count'))->toBe(4);
});

it('holds the open-submission cap when one account sends several names at once', function () {
    config(['hmo.limits.open_submissions' => 2]);
    $user = patient_account();
    $jobs = array_map(fn (string $name) => fn () => app(HmoSubmissions::class)->submit($user, $name)['created'], ['Unknown Sample Alpha', 'Quorum Sample Bravo', 'Zephyr Sample Charlie', 'Nimbus Sample Delta']);

    $outcomes = wi_outcomes(wi_race($jobs));
    sort($outcomes);

    expect($outcomes)->toBe([HmoRefused::class, HmoRefused::class, 'ok', 'ok'])->and(DB::table('hmo_submissions')->count())->toBe(2);
});

it('lets exactly one of two simultaneous merges win', function (bool $opposite) {
    $a = hmo_org('Kalinaw Sample Care');
    $b = hmo_org('Malaya Sample Health');
    $c = hmo_org('Liwayway Sample Plans');
    $admin = account(Role::Admin);
    $jobs = array_map(fn (array $p) => function () use ($admin, $p) {
        app(HmoMerger::class)->merge($admin, $p[0], $p[1], 'Simultaneous merge test');

        return true;
    }, $opposite ? [[$a, $b], [$b, $a]] : [[$a, $b], [$a, $c]]);

    $outcomes = wi_outcomes(wi_race($jobs));
    sort($outcomes);

    expect($outcomes)->toBe([HmoRefused::class, 'ok'])
        ->and(DB::table('hmo_merge_history')->count())->toBe(1)
        ->and(DB::table('hmos')->where('status', 'MERGED')->count())->toBe(1)
        ->and(DB::table('hmo_redirects')->count())->toBe(1);
})->with(['opposite directions' => true, 'same source, two destinations' => false]);

it('never leaves a card on an organization that a merge emptied, and saves one card once', function () {
    $a = hmo_org('Kalinaw Sample Care');
    $b = hmo_org('Malaya Sample Health');
    $admin = account(Role::Admin);
    $user = patient_account();
    $profile = (string) PatientProfile::where('user_id', $user->id)->value('id');
    $save = fn () => app(HmoMemberships::class)->create($user, ['patient_profile_id' => $profile, 'hmo_id' => $a, 'membership_number' => 'ZX00003333', 'member_name' => 'Ana Santos'])->membership->id;

    $results = wi_race([$save, $save, fn () => app(HmoMerger::class)->merge($admin, $a, $b, 'Simultaneous merge test')['merge_id']]);

    $saved = DB::table('hmo_memberships')->get();
    expect(array_key_exists('ok', $results[2]))->toBeTrue()
        ->and($saved->count())->toBeLessThanOrEqual(1)
        ->and($saved->where('hmo_id', $a)->count())->toBe(0);
});
