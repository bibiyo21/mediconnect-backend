<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Events\HmoDirectoryChanged;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Services\Outbox;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Plans and benefits (§12.6): only facts from a stated source, never invented. Patients see a plan only when it is VERIFIED, in date and
 * its organization is listed; a benefit always carries its source and verifier (database constraint).
 */
final class HmoPlans
{
    private const PLAN_FIELDS = ['plan_name', 'plan_code', 'plan_category', 'coverage_type', 'effective_from', 'effective_until', 'consultation_limit', 'copay_rule', 'loa_required', 'eligibility_notes', 'verification_status', 'source_reference'];

    public function __construct(private readonly OrganizationLocks $locks, private readonly RecordsAudit $audit, private readonly Outbox $outbox) {}

    /**
     * @param  list<string>  $hmoIds
     * @return array<string, list<\stdClass>> plans with `benefits`, by organization id
     */
    public function forOrganizations(array $hmoIds, bool $publicOnly): array
    {
        $query = DB::table('hmo_plans')->whereIn('hmo_id', $hmoIds)->orderBy('plan_name')->orderBy('id');
        if ($publicOnly) {
            $today = now('Asia/Manila')->toDateString();
            $query->where('verification_status', 'VERIFIED')
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $today));
        }
        $plans = $query->get();
        $benefits = DB::table('hmo_plan_benefits')->whereIn('hmo_plan_id', $plans->pluck('id'))->orderBy('benefit_type')->orderBy('id')->get()->groupBy('hmo_plan_id');
        $out = [];
        foreach ($plans as $plan) {
            $plan->benefits = $benefits->get($plan->id)?->all() ?? [];
            $out[$plan->hmo_id][] = $plan;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $data */
    public function create(User $admin, string $hmoId, array $data): \stdClass
    {
        return $this->write(function () use ($hmoId, $data) {
            $this->locks->lockForUse($hmoId, false);
            $id = (string) Str::uuid7();
            $row = [...array_intersect_key($data, array_flip(self::PLAN_FIELDS)), 'id' => $id, 'hmo_id' => $hmoId, 'created_at' => now(), 'updated_at' => now()];
            $this->assertSourced((object) $row);
            DB::table('hmo_plans')->insert($row);
            $this->audit->record('hmo.plan_created', 'hmo_plan', $id, ['hmo_id' => $hmoId, 'verification_status' => $row['verification_status'] ?? 'UNVERIFIED']);

            return $this->find($hmoId, $id);
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $admin, string $hmoId, string $planId, array $data): \stdClass
    {
        return $this->write(function () use ($hmoId, $planId, $data) {
            $this->locks->lockForUse($hmoId, false);
            $plan = $this->lockPlan($hmoId, $planId);
            $changes = array_intersect_key($data, array_flip(self::PLAN_FIELDS));
            $after = (object) [...(array) $plan, ...$changes];
            $this->assertSourced($after);
            if ($after->effective_from !== null && $after->effective_until !== null && $after->effective_until < $after->effective_from) {
                throw HmoRefused::field('effective_until', 'invalid_period', 'The end date is before the start date.');
            }
            DB::table('hmo_plans')->where('id', $planId)->update([...$changes, 'updated_at' => now()]);
            $this->outbox->record(new HmoDirectoryChanged($hmoId));
            $this->audit->record('hmo.plan_updated', 'hmo_plan', $planId, ['before' => array_intersect_key((array) $plan, $changes), 'after' => $changes]);

            return $this->find($hmoId, $planId);
        });
    }

    /** @param  array{benefit_type: string, description: string, limit_amount?: int|null, currency?: string|null, limit_count?: int|null, source_reference: string}  $data */
    public function addBenefit(User $admin, string $hmoId, string $planId, array $data): \stdClass
    {
        return $this->write(function () use ($admin, $hmoId, $planId, $data) {
            $this->locks->lockForUse($hmoId, false);
            $this->lockPlan($hmoId, $planId);
            $id = (string) Str::uuid7();
            DB::table('hmo_plan_benefits')->insert([...$data, 'id' => $id, 'hmo_plan_id' => $planId, 'verified_by' => $admin->id, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('hmo.benefit_added', 'hmo_plan', $planId, ['benefit_id' => $id]);

            return $this->find($hmoId, $planId);
        });
    }

    /** A wrong benefit is removed; the audit log keeps what it said. */
    public function removeBenefit(User $admin, string $hmoId, string $planId, string $benefitId): void
    {
        $this->write(function () use ($hmoId, $planId, $benefitId) {
            $this->locks->lockForUse($hmoId, false);
            $this->lockPlan($hmoId, $planId);
            $benefit = DB::table('hmo_plan_benefits')->where('id', $benefitId)->where('hmo_plan_id', $planId)->lockForUpdate()->first();
            if ($benefit === null) {
                throw HmoRefused::notFound('The benefit');
            }
            DB::table('hmo_plan_benefits')->where('id', $benefitId)->delete();
            $this->audit->record('hmo.benefit_removed', 'hmo_plan', $planId, ['benefit' => (array) $benefit]);
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function write(\Closure $work): mixed
    {
        try {
            return $this->locks->transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw new HmoRefused('plan_code_conflict', 'This organization already has a plan with that code.');
        }
    }

    private function lockPlan(string $hmoId, string $planId): \stdClass
    {
        return DB::table('hmo_plans')->where('id', $planId)->where('hmo_id', $hmoId)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The plan');
    }

    private function find(string $hmoId, string $planId): \stdClass
    {
        foreach ($this->forOrganizations([$hmoId], false)[$hmoId] ?? [] as $plan) {
            if ($plan->id === $planId) {
                return $plan;
            }
        }

        throw HmoRefused::notFound('The plan');
    }

    private function assertSourced(\stdClass $plan): void
    {
        if (($plan->verification_status ?? 'UNVERIFIED') === 'VERIFIED' && trim((string) ($plan->source_reference ?? '')) === '') {
            throw HmoRefused::field('source_reference', 'source_required', 'A source reference is required to verify a plan.');
        }
    }
}
