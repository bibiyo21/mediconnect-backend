<?php

use App\Modules\Payments\Exceptions\CommissionRuleRefused;
use App\Modules\Payments\Services\CommissionRuleAdmin;
use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Commission rule changes on real parallel database sessions with committed data (CLAUDE.md §28.4). One advisory lock serialises changes
 * and PostgreSQL's no-overlap constraint backstops it: of two changes started together, one wins, the other is refused, and the history
 * never holds two rules for the same moment.
 */

beforeEach(function () {
    config(['appointments.lock_timeout_ms' => 5000]);
    fresh_test_database();
    $this->seed(RbacSeeder::class);
    $this->finance = account(Role::FinanceOfficer);
    $this->start = CarbonImmutable::now()->addDays(3);
});

afterEach(fn () => fresh_test_database());

/** The history has no gap and no overlap: each rule ends where the next one starts, and the last is open. */
function history_is_whole(): void
{
    $rules = DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->orderBy('effective_from')->get();
    foreach ($rules as $i => $rule) {
        $next = $rules[$i + 1] ?? null;
        expect($next === null ? $rule->effective_until : CarbonImmutable::parse($rule->effective_until)->equalTo(CarbonImmutable::parse($next->effective_from)))
            ->toBeIn([null, true]);
    }
}

it('lets one of two rate changes for the same start win and refuses the other', function () {
    $actor = $this->finance;
    $start = $this->start;
    $change = fn (int $bps) => function () use ($bps, $actor, $start) {
        app(CommissionRuleAdmin::class)->create($bps, $start, 'Board-approved rate', false, $actor);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$change(500), $change(900)]));
    sort($outcomes);

    expect($outcomes)->toBe([CommissionRuleRefused::class, 'ok'])
        ->and(DB::table('platform_commissions')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(1);
    history_is_whole();
});

it('keeps the history whole when two changes with different starts arrive together', function () {
    $actor = $this->finance;
    $first = $this->start;
    $second = $this->start->addDays(5);
    $change = fn (int $bps, CarbonImmutable $at) => function () use ($bps, $at, $actor) {
        app(CommissionRuleAdmin::class)->create($bps, $at, 'Board-approved rate', false, $actor);

        return true;
    };

    $outcomes = wi_outcomes(wi_race([$change(500, $first), $change(900, $second)]));

    // Either order is valid: both land, or the later start went first and the earlier one was refused as not after the latest rule.
    expect($outcomes)->each->toBeIn(['ok', CommissionRuleRefused::class])->and(in_array('ok', $outcomes, true))->toBeTrue();
    history_is_whole();
});
