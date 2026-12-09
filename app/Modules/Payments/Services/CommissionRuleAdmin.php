<?php

namespace App\Modules\Payments\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Exceptions\CommissionRuleRefused;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use App\Shared\Enums\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type Rule object{id: string, rate_basis_points: int|null, fixed_amount: int|null, currency: string, gateway_fee_bearer: string, effective_from: string, effective_until: string|null, reason: string|null, created_by: string|null, created_at: string}
 *
 * Administration of the PLATFORM commission rule (D-21). A change is a new row appended after the latest one, never an edit: the rule it
 * replaces is only ended (effective_until) where the new one starts, so the history stays whole. It must start at least `min_lead_hours`
 * from now, so it is never retroactive and never reaches a payment already captured: those keep the snapshot written at capture
 * (payment_commission_snapshots, append-only), whatever happens here. Changes are serialised by one advisory lock, and PostgreSQL's
 * no-overlap constraint is the backstop. Gateway-fee terms are not touched: the new rule carries the bearer of the rule it follows.
 */
final class CommissionRuleAdmin
{
    /** Key of the transaction-level advisory lock that serialises rule changes. */
    private const LOCK = 'platform_commissions:PLATFORM';

    public function __construct(private readonly RecordsAudit $audit) {}

    /**
     * The rule history, newest start first. Each rule's status at this moment comes from status().
     *
     * @return LengthAwarePaginator<int, Rule>
     */
    public function history(int $perPage): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, Rule> $page */
        $page = DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->where('currency', $this->currency())
            ->orderByDesc('effective_from')->orderByDesc('id')->paginate($perPage);

        return $page;
    }

    /**
     * @param  Rule  $rule
     * @return 'ACTIVE'|'SCHEDULED'|'ENDED'
     */
    public function status(object $rule, CarbonImmutable $now): string
    {
        if (CarbonImmutable::parse($rule->effective_from)->greaterThan($now)) {
            return 'SCHEDULED';
        }

        return $rule->effective_until !== null && CarbonImmutable::parse($rule->effective_until)->lessThanOrEqualTo($now) ? 'ENDED' : 'ACTIVE';
    }

    /**
     * Appends a rule of `$basisPoints` starting at `$effectiveFrom`. The lead time is checked here, under the lock, against the application
     * clock (not the database clock); the request only repeats it for a friendlier answer. The start is cut to whole seconds first: Laravel
     * binds timestamps without a fraction, so every comparison here must use the value that is stored, or a start a fraction after the latest
     * rule would pass the check and then end that rule at (or before) its own start.
     *
     * @return Rule
     */
    public function create(int $basisPoints, CarbonImmutable $effectiveFrom, string $reason, bool $highConfirmed, User $actor): object
    {
        $effectiveFrom = $effectiveFrom->utc()->startOfSecond();

        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($basisPoints, $effectiveFrom, $reason, $highConfirmed, $actor) {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);

                $now = CarbonImmutable::now();
                $earliest = $now->addHours((int) config('payments.commission.min_lead_hours'));
                if ($effectiveFrom->lessThan($earliest)) {
                    throw CommissionRuleRefused::field('effective_from', 'too_soon', 'A new rate must start at least '.(int) config('payments.commission.min_lead_hours').' hours from now. It is never applied backwards.');
                }
                if ($basisPoints > (int) config('payments.commission.high_confirm_bps') && ! $highConfirmed) {
                    throw CommissionRuleRefused::field('confirm_high', 'confirmation_required', 'A rate this high needs confirm_high: true.');
                }

                /** @var object{id: string, rate_basis_points: int|null, fixed_amount: int|null, gateway_fee_bearer: string, effective_from: string, effective_until: string|null}|null $latest */
                $latest = DB::table('platform_commissions')->where('scope_type', 'PLATFORM')->where('currency', $this->currency())
                    ->orderByDesc('effective_from')->first();
                if ($latest === null) {
                    throw new CommissionRuleRefused('no_platform_rule', 'There is no platform rule to follow. It is created with the system, not here.');
                }
                if (CarbonImmutable::parse($latest->effective_from)->greaterThanOrEqualTo($effectiveFrom)) {
                    // A rule already set (or scheduled) starts at or after this time; a rule is never inserted into the past of another.
                    throw new CommissionRuleRefused('not_after_latest_rule', 'A rule already starts at or after this time. A new rate must start after the latest rule.');
                }
                if ($latest->effective_until === null || CarbonImmutable::parse($latest->effective_until)->greaterThan($effectiveFrom)) {
                    DB::table('platform_commissions')->where('id', $latest->id)->update(['effective_until' => $effectiveFrom]);
                }

                $id = (string) Str::uuid7();
                DB::table('platform_commissions')->insert([
                    'id' => $id, 'scope_type' => 'PLATFORM', 'scope_id' => null, 'rate_basis_points' => $basisPoints, 'fixed_amount' => null,
                    'currency' => $this->currency(), 'gateway_fee_bearer' => $latest->gateway_fee_bearer, 'effective_from' => $effectiveFrom,
                    'created_by' => $actor->id, 'reason' => $reason,
                ]);
                $this->audit->record('commission_rules.created', 'platform_commission', $id, [
                    'old_bps' => $latest->rate_basis_points, 'new_bps' => $basisPoints, 'old_fixed_amount' => $latest->fixed_amount,
                    'previous_rule_id' => $latest->id, 'effective_from' => $effectiveFrom->utc()->toIso8601String(),
                    'high_rate_confirmed' => $highConfirmed, 'reason' => $reason,
                ]);

                /** @var Rule $created */
                $created = DB::table('platform_commissions')->where('id', $id)->sole();

                return $created;
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw CommissionRuleRefused::busy();
            }
            if ($e->getCode() === '23P01') { // the no-overlap constraint: a rule appeared that the lock did not see (a manual SQL change)
                throw new CommissionRuleRefused('overlaps_rule', 'The new rate overlaps a rule already set.', ErrorCode::InvalidStateTransition);
            }
            throw $e;
        }
    }

    private function currency(): string
    {
        return (string) config('payments.commission.currency');
    }
}
