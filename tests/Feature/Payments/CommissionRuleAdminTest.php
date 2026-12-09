<?php

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Payments\Exceptions\CommissionRuleRefused;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\CommissionRuleAdmin;
use App\Modules\Payments\Services\CommissionRules;
use App\Modules\Rbac\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Seeders\SchedulingPolicySeeder;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Commission rule administration (Phase 6): the PLATFORM rate is read and changed through the API. A change is a new row that starts at
 * least 24 hours from now, history is never edited, captured payments keep their snapshot, and every change is audited with old and new rate.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-03 10:00', 'Asia/Manila'));
    seed_roles();
    [$this->finance, $this->financeHeaders] = admin_session(Role::FinanceOfficer);
    $this->start = CarbonImmutable::now()->addDays(2)->utc();
});

/** A rate change with a fresh Idempotency-Key unless one is given. */
function rate(array $headers, int $bps, ?CarbonImmutable $from = null, array $extra = [], ?string $key = null)
{
    return po('POST', 'admin/commission-rules', $headers, [
        'bps' => $bps, 'effective_from' => ($from ?? CarbonImmutable::now()->addDays(2))->utc()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Board-approved rate for 2027', ...$extra,
    ], $key);
}

describe('permission', function () {
    it('lets only Finance and Super Admin read and change the rate', function () {
        foreach ([Role::FinanceOfficer, Role::SuperAdmin] as $role) {
            [, $headers] = admin_session($role);
            po_read('admin/commission-rules', $headers)->assertOk();
        }
        foreach ([Role::Admin, Role::MedicalAdmin, Role::SupportAgent, Role::Moderator, Role::ClinicManager, Role::ClinicStaff, Role::Doctor, Role::Patient] as $role) {
            [, $headers] = admin_session($role);
            po_read('admin/commission-rules', $headers)->assertForbidden();
            rate($headers, 500, $this->start)->assertForbidden();
        }
        expect(DB::table('platform_commissions')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(0);
    });

    it('needs a signed-in user, and a fresh step-up to change the rate', function () {
        $this->getJson('/api/v1/admin/commission-rules')->assertUnauthorized();
        $this->postJson('/api/v1/admin/commission-rules', [], ['Idempotency-Key' => (string) Str::uuid7()])->assertUnauthorized();
        [, $weak] = admin_session(Role::FinanceOfficer, stepUp: false);
        po_read('admin/commission-rules', $weak)->assertOk();
        rate($weak, 500, $this->start)->assertStatus(401)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        expect(DB::table('platform_commissions')->count())->toBe(1);
    });

    it('refuses a sign-in that has not satisfied MFA, on read and on change', function () {
        $limited = bearer(native_login(account(Role::FinanceOfficer))->json('data.tokens.access_token'));
        po_read('admin/commission-rules', $limited)->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
        rate($limited, 500, $this->start)->assertStatus(401)->assertJsonPath('code', 'MFA_REQUIRED');
        expect(DB::table('platform_commissions')->count())->toBe(1)->and(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(0);
    });

    it('lets a Finance Officer change the rate without a second person (no maker-checker)', function () {
        rate($this->financeHeaders, 750, $this->start)->assertCreated();
        expect(DB::table('platform_commissions')->where('rate_basis_points', 750)->value('created_by'))->toBe($this->finance->id);
    });
});

describe('the rate', function () {
    it('accepts a whole number from 0 to 10000 and nothing else', function () {
        foreach ([-1, 10001, 1.5, '1500', true, null, []] as $bad) {
            rate($this->financeHeaders, 0, $this->start, ['bps' => $bad])->assertStatus(422)->assertJsonValidationErrors('bps');
        }
        po('POST', 'admin/commission-rules', $this->financeHeaders, ['effective_from' => $this->start->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Board-approved rate'])->assertStatus(422)->assertJsonValidationErrors('bps');
        expect(DB::table('platform_commissions')->count())->toBe(1);

        rate($this->financeHeaders, 0, $this->start->addDays(1))->assertCreated()->assertJsonPath('data.bps', 0);
    });

    it('needs confirm_high: true above 3000 basis points, and not at 3000', function () {
        rate($this->financeHeaders, 3000, $this->start)->assertCreated()->assertJsonPath('data.bps', 3000);
        foreach ([[], ['confirm_high' => false], ['confirm_high' => 'true'], ['confirm_high' => 1]] as $i => $extra) {
            rate($this->financeHeaders, 3001, $this->start->addDays(2 + $i), $extra)->assertStatus(422)->assertJsonValidationErrors('confirm_high');
        }
        expect(DB::table('platform_commissions')->count())->toBe(2);
        rate($this->financeHeaders, 3001, $this->start->addDays(10), ['confirm_high' => true])->assertCreated();
        rate($this->financeHeaders, 10000, $this->start->addDays(11), ['confirm_high' => true])->assertCreated()->assertJsonPath('data.bps', 10000);
    });

    it('needs a reason', function () {
        foreach ([null, '', 'ok', str_repeat('x', 501)] as $reason) {
            rate($this->financeHeaders, 500, $this->start, ['reason' => $reason])->assertStatus(422)->assertJsonValidationErrors('reason');
        }
    });
});

describe('start time', function () {
    it('must be at least 24 hours from now: never retroactive, never immediate', function () {
        $now = CarbonImmutable::now();
        foreach ([$now->subDay(), $now->subSecond(), $now, $now->addHours(1), $now->addHours(24)->subSecond()] as $early) {
            rate($this->financeHeaders, 500, $early)->assertStatus(422)->assertJsonValidationErrors('effective_from');
        }
        expect(DB::table('platform_commissions')->count())->toBe(1);

        rate($this->financeHeaders, 500, $now->addHours(24))->assertCreated();
        expect(CarbonImmutable::parse(DB::table('platform_commissions')->where('rate_basis_points', 500)->value('effective_from'))->equalTo($now->addHours(24)))->toBeTrue();
    });

    it('needs a time with an offset, and stores it in UTC', function () {
        foreach (['2027-03-10', '2027-03-10T10:00:00', 'next week', '2027-03-10 10:00:00+08:00', '2027-13-45T10:00:00Z', 12345] as $bad) {
            rate($this->financeHeaders, 500, $this->start, ['effective_from' => $bad])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        }
        rate($this->financeHeaders, 500, $this->start, ['effective_from' => '2027-03-10T09:00:00+08:00'])->assertCreated()->assertJsonPath('data.effective_from', '2027-03-10T01:00:00+00:00');
    });

    it('cuts a fraction of a second off the start and never answers 500', function () {
        // Stored values have whole seconds, so the checks use whole seconds too.
        rate($this->financeHeaders, 500, $this->start, ['effective_from' => $this->start->format('Y-m-d\TH:i:s').'.987Z'])->assertCreated()
            ->assertJsonPath('data.effective_from', $this->start->format('Y-m-d\TH:i:sP'));
        // A start a fraction after the latest rule is the latest rule's own start once cut: a clean 409, not a failed CHECK.
        rate($this->financeHeaders, 600, $this->start, ['effective_from' => $this->start->format('Y-m-d\TH:i:s').'.500+00:00'])
            ->assertStatus(409)->assertJsonPath('reason_code', 'not_after_latest_rule');
        // The 24 hour rule is judged on the cut value: 24 hours and a fraction is fine, a fraction short of it is not.
        $edge = CarbonImmutable::now()->addHours(24);
        rate($this->financeHeaders, 700, $edge->addDays(20), ['effective_from' => $edge->addDays(20)->format('Y-m-d\TH:i:s').'.999Z'])->assertCreated();
        rate($this->financeHeaders, 800, $edge->subSecond(), ['effective_from' => $edge->subSecond()->format('Y-m-d\TH:i:s').'.999Z'])->assertStatus(422)->assertJsonValidationErrors('effective_from');
        expect(DB::table('platform_commissions')->count())->toBe(3)->and(DB::select('SHOW TIME ZONE')[0]->TimeZone)->toBe('UTC');
    });

    it('rechecks the lead time under lock, whatever the request validation did', function () {
        $service = app(CommissionRuleAdmin::class);
        expect(fn () => $service->create(500, CarbonImmutable::now()->addHour(), 'Board-approved rate', false, $this->finance))
            ->toThrow(CommissionRuleRefused::class)
            ->and(fn () => $service->create(5000, CarbonImmutable::now()->addDays(3), 'Board-approved rate', false, $this->finance))
            ->toThrow(CommissionRuleRefused::class)
            ->and(DB::table('platform_commissions')->count())->toBe(1);
    });
});

describe('history', function () {
    it('appends a rule and only ends the one before it', function () {
        $seed = DB::table('platform_commissions')->sole();
        $response = rate($this->financeHeaders, 1200, $this->start)->assertCreated()
            ->assertJsonPath('data.bps', 1200)->assertJsonPath('data.status', 'SCHEDULED')->assertJsonPath('data.scope_type', 'PLATFORM')
            ->assertJsonPath('data.created_by', $this->finance->id)->assertJsonPath('data.reason', 'Board-approved rate for 2027')
            ->assertJsonPath('data.fixed_amount', null)->assertJsonPath('data.effective_until', null);

        $old = DB::table('platform_commissions')->where('id', $seed->id)->first();
        $new = DB::table('platform_commissions')->where('id', $response->json('data.id'))->first();
        expect(DB::table('platform_commissions')->count())->toBe(2)
            // The old rule is the same row with the same terms; only its end moved, to the start of the new one.
            ->and([...(array) $old, 'effective_until' => null])->toEqual((array) $seed)
            ->and($old->effective_until)->toBe($new->effective_from)
            ->and($new)->rate_basis_points->toBe(1200)->fixed_amount->toBeNull()->scope_id->toBeNull()->currency->toBe('PHP')->gateway_fee_bearer->toBe($seed->gateway_fee_bearer);
    });

    it('lists every rule, newest first, with its status now', function () {
        rate($this->financeHeaders, 1000, $this->start)->assertCreated();
        rate($this->financeHeaders, 1500, $this->start->addDays(30))->assertCreated();
        $list = po_read('admin/commission-rules', $this->financeHeaders)->assertOk();

        expect($list->json('data.*.bps'))->toBe([1500, 1000, 0])
            ->and($list->json('data.*.status'))->toBe(['SCHEDULED', 'SCHEDULED', 'ACTIVE'])
            ->and($list->json('meta.total'))->toBe(3);
        // The first rate starts and the next waits.
        $this->travelTo($this->start->addDay());
        [, $later] = admin_session(Role::FinanceOfficer);
        expect(po_read('admin/commission-rules', $later)->json('data.*.status'))->toBe(['SCHEDULED', 'ACTIVE', 'ENDED']);
        po_read('admin/commission-rules?per_page=2&page=2', $later)->assertOk()->assertJsonPath('meta.last_page', 2)->assertJsonCount(1, 'data');
        po_read('admin/commission-rules?per_page=101', $later)->assertStatus(422);
    });

    it('refuses a rate that would start at or before the latest rule, and changes nothing', function () {
        rate($this->financeHeaders, 1000, $this->start->addDays(10))->assertCreated();
        $before = DB::table('platform_commissions')->orderBy('effective_from')->get();
        foreach ([$this->start->addDays(10), $this->start->addDays(5)] as $at) {
            rate($this->financeHeaders, 2000, $at)->assertStatus(409)->assertJsonPath('reason_code', 'not_after_latest_rule');
        }
        expect(DB::table('platform_commissions')->orderBy('effective_from')->get())->toEqual($before)
            ->and(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(1);
    });

    it('keeps the rules fixed in PostgreSQL too: no edit of a rate, no delete, no overlap', function () {
        rate($this->financeHeaders, 1000, $this->start)->assertCreated();
        $id = (string) DB::table('platform_commissions')->where('rate_basis_points', 1000)->value('id');
        $sqlState = function (Closure $statement): string {
            try {
                DB::transaction($statement);
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }

            return 'none';
        };
        expect($sqlState(fn () => DB::table('platform_commissions')->where('id', $id)->update(['rate_basis_points' => 1])))->not->toBe('none')
            ->and($sqlState(fn () => DB::table('platform_commissions')->where('id', $id)->update(['reason' => 'changed later'])))->not->toBe('none')
            ->and($sqlState(fn () => DB::table('platform_commissions')->where('id', $id)->delete()))->not->toBe('none')
            ->and($sqlState(fn () => DB::table('platform_commissions')->insert(['id' => (string) Str::uuid7(), 'scope_type' => 'PLATFORM', 'rate_basis_points' => 1, 'gateway_fee_bearer' => 'PLATFORM', 'effective_from' => $this->start->addDay()])))->toBe('23P01');
    });
});

describe('captured payments', function () {
    it('keeps the snapshot of a payment captured before the change, and applies the new rate only to later captures', function () {
        $this->seed(SchedulingPolicySeeder::class);
        $this->seed(SpecialtySeeder::class);
        [$doctor] = payout_doctor();
        $before = earn($doctor, 100000);
        $paymentBefore = Payment::query()->findOrFail($before['payment']);
        $rules = app(CommissionRules::class);
        expect($rules->snapshot($paymentBefore, app(PayableAppointments::class)->find($before['appointment'])))->toBe(0);
        $snapshot = fn (string $payment) => DB::table('payment_commission_snapshots')->where('payment_id', $payment)->first();
        $kept = $snapshot($before['payment']);

        rate($this->financeHeaders, 1000, $this->start)->assertCreated();
        rate($this->financeHeaders, 2500, $this->start->addDays(10))->assertCreated();

        // The captured payment still shows the 0% it was charged, and its snapshot row is exactly as written.
        expect($snapshot($before['payment']))->toEqual($kept)->and($kept)->rate_basis_points->toBe(0)->commission_amount->toBe(0)
            ->and($rules->snapshot($paymentBefore, app(PayableAppointments::class)->find($before['appointment'])))->toBe(0);

        // A capture when the 10% rate is in force pays 10%, and one before it still pays 0%.
        $after = earn($doctor, 100000);
        $paymentAfter = Payment::query()->findOrFail($after['payment']);
        $paymentAfter->paid_at = $this->start->addDay();
        expect($rules->snapshot($paymentAfter, app(PayableAppointments::class)->find($after['appointment'])))->toBe(10000)
            ->and($snapshot($after['payment']))->rate_basis_points->toBe(1000);
        $early = earn($doctor, 100000);
        $paymentEarly = Payment::query()->findOrFail($early['payment']);
        $paymentEarly->paid_at = $this->start->subSecond();
        expect($rules->snapshot($paymentEarly, app(PayableAppointments::class)->find($early['appointment'])))->toBe(0);

        // PostgreSQL refuses to change a snapshot, whatever the rules say.
        foreach ([fn () => DB::table('payment_commission_snapshots')->update(['commission_amount' => 1]), fn () => DB::table('payment_commission_snapshots')->delete()] as $change) {
            expect(fn () => DB::transaction($change))->toThrow(QueryException::class);
        }
    });
});

describe('idempotency and audit', function () {
    it('needs an Idempotency-Key', function () {
        test()->postJson('/api/v1/admin/commission-rules', ['bps' => 500, 'effective_from' => $this->start->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Board-approved rate'], $this->financeHeaders)
            ->assertStatus(400)->assertJsonPath('code', 'BAD_REQUEST');
        expect(DB::table('platform_commissions')->count())->toBe(1);
    });

    it('answers a retry of the same request with the same rule, once', function () {
        $key = (string) Str::uuid7();
        $first = rate($this->financeHeaders, 800, $this->start, [], $key)->assertCreated();
        $again = rate($this->financeHeaders, 800, $this->start, [], $key)->assertCreated();

        expect($again->json('data.id'))->toBe($first->json('data.id'))
            ->and(DB::table('platform_commissions')->count())->toBe(2)
            ->and(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(1);
        // The same key with a different body is a mistake, not a retry.
        rate($this->financeHeaders, 900, $this->start, [], $key)->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
        expect(DB::table('platform_commissions')->count())->toBe(2);
    });

    it('does not replay a stored answer to someone who lost the permission', function () {
        $key = (string) Str::uuid7();
        rate($this->financeHeaders, 800, $this->start, [], $key)->assertCreated();
        $this->finance->removeRole(Role::FinanceOfficer->value);
        rate($this->financeHeaders, 800, $this->start, [], $key)->assertForbidden();
    });

    it('records who changed the rate, the old and the new rate, when it starts and why', function () {
        rate($this->financeHeaders, 3500, $this->start, ['confirm_high' => true, 'reason' => 'Annual review, board minute 14'])->assertCreated();
        $seed = DB::table('platform_commissions')->where('rate_basis_points', 0)->value('id');
        $audit = DB::table('audit_logs')->where('action', 'commission_rules.created')->sole();
        $changes = json_decode($audit->changes, true);

        expect($audit)->subject_type->toBe('platform_commission')->actor_user_id->toBe($this->finance->id)
            ->and($audit->subject_id)->toBe(DB::table('platform_commissions')->where('rate_basis_points', 3500)->value('id'))
            ->and($changes)->toMatchArray([
                'old_bps' => 0, 'new_bps' => 3500, 'previous_rule_id' => $seed, 'high_rate_confirmed' => true, 'reason' => 'Annual review, board minute 14',
                'effective_from' => $this->start->format('Y-m-d\TH:i:sP'),
            ]);
    });

    it('records nothing when the change is refused', function () {
        rate($this->financeHeaders, 3500, $this->start)->assertStatus(422);
        rate($this->financeHeaders, 500, CarbonImmutable::now()->addHour())->assertStatus(422);
        expect(DB::table('audit_logs')->where('action', 'commission_rules.created')->count())->toBe(0);
    });
});
