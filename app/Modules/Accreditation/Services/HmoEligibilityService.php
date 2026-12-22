<?php

namespace App\Modules\Accreditation\Services;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Accreditation\DTOs\AcceptedHmo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class HmoEligibilityService implements HmoEligibility
{
    public function acceptance(string $doctorId, string $locationId, string $consultationType, string $hmoId, ?string $planId, string $date): array
    {
        $rows = $this->verified($date, $date)->where('a.doctor_profile_id', $doctorId)->where('a.hmo_id', $hmoId)->where('a.consultation_type', $consultationType)
            // Acceptance at one location never implies another (§12.8).
            ->where('a.clinic_location_id', $locationId)
            ->where(fn ($q) => $q->whereNull('a.hmo_plan_id')->when($planId !== null, fn ($w) => $w->orWhere('a.hmo_plan_id', $planId)))
            // The plan's own row speaks for the plan before the organization-wide one.
            ->orderByRaw('a.hmo_plan_id IS NULL')->get(['a.loa_required']);
        $first = $rows->first();

        return ['accepted' => $first !== null, 'loa_required' => $first?->loa_required];
    }

    public function accredited(string $locationId, string $hmoId, string $date): bool
    {
        return $this->inDate(DB::table('hmo_clinic_accreditations as a')->join('hmos as h', 'h.id', '=', 'a.hmo_id'), $date, $date)
            ->where('a.clinic_location_id', $locationId)->where('a.hmo_id', $hmoId)->exists();
    }

    public function acceptedBy(string $doctorId, string $from, string $until): array
    {
        // Overlapping the whole window; each row's dates are then narrowed to its plan's, so a plan ending soon ends its keys too.
        $rows = $this->live($this->inDate(DB::table('hmo_doctor_acceptance as a')->join('hmos as h', 'h.id', '=', 'a.hmo_id')->leftJoin('hmo_plans as p', 'p.id', '=', 'a.hmo_plan_id'), $from, $until))
            ->where('a.doctor_profile_id', $doctorId)
            ->where(fn ($q) => $q->whereNull('a.hmo_plan_id')->orWhere(fn ($plan) => $plan->where('p.verification_status', 'VERIFIED')
                ->where(fn ($w) => $w->whereNull('p.effective_from')->orWhere('p.effective_from', '<=', $until))
                ->where(fn ($w) => $w->whereNull('p.effective_until')->orWhere('p.effective_until', '>=', $from))))
            ->get(['a.hmo_id', 'a.clinic_location_id', 'a.consultation_type', 'a.effective_from', 'a.effective_until', 'p.effective_from as plan_from', 'p.effective_until as plan_until']);

        return array_values($rows->map(fn (\stdClass $r) => new AcceptedHmo($r->hmo_id, $r->clinic_location_id, $r->consultation_type,
            max((string) $r->effective_from, (string) $r->plan_from), array_filter([$r->effective_until, $r->plan_until]) === [] ? null : min(array_filter([$r->effective_until, $r->plan_until]))))->all());
    }

    public function doctorsAccepting(string $hmoId, string $date, ?string $consultationType = null, ?string $city = null, ?string $clinicId = null): array
    {
        $query = $this->live($this->verified($date, $date))->where('a.hmo_id', $hmoId)
            ->when($consultationType !== null, fn ($q) => $q->where('a.consultation_type', $consultationType));
        if ($city !== null || $clinicId !== null) {
            $query->whereExists(fn ($s) => $s->from('clinic_locations as l')->whereColumn('l.id', 'a.clinic_location_id')
                ->when($city !== null, fn ($q) => $q->whereRaw('lower(l.city) = lower(?)', [$city]))
                ->when($clinicId !== null, fn ($q) => $q->where('l.clinic_id', $clinicId)));
        }

        return array_values(array_map('strval', $query->distinct()->pluck('a.doctor_profile_id')->all()));
    }

    public function doctorsWithAcceptance(string $hmoId): array
    {
        return array_values(array_map('strval', DB::table('hmo_doctor_acceptance')->where('hmo_id', $hmoId)->distinct()->pluck('doctor_profile_id')->all()));
    }

    /** As the public list: an in-person acceptance counts only while the doctor is assigned there and the location and clinic are active. */
    private function live(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('a.clinic_location_id')->orWhereExists(fn ($s) => $s->from('doctor_clinic_assignments as s')
            ->join('clinic_locations as cl', 'cl.id', '=', 's.clinic_location_id')->join('clinics as c', 'c.id', '=', 'cl.clinic_id')
            ->whereColumn('s.clinic_location_id', 'a.clinic_location_id')->whereColumn('s.doctor_profile_id', 'a.doctor_profile_id')
            ->where('s.status', 'ACTIVE')->where('cl.status', 'ACTIVE')->where('c.status', 'ACTIVE')));
    }

    /** Verified, in date, listed organization; a plan-only row also needs its plan verified and in date. */
    private function verified(string $from, string $until): Builder
    {
        return $this->inDate(DB::table('hmo_doctor_acceptance as a')->join('hmos as h', 'h.id', '=', 'a.hmo_id')->leftJoin('hmo_plans as p', 'p.id', '=', 'a.hmo_plan_id'), $from, $until)
            ->where(fn ($q) => $q->whereNull('a.hmo_plan_id')->orWhere(fn ($plan) => $plan->where('p.verification_status', 'VERIFIED')
                ->where(fn ($w) => $w->whereNull('p.effective_from')->orWhere('p.effective_from', '<=', $from))
                ->where(fn ($w) => $w->whereNull('p.effective_until')->orWhere('p.effective_until', '>=', $from))));
    }

    private function inDate(Builder $query, string $from, string $until): Builder
    {
        return $query->where('a.verification_status', 'VERIFIED')->where('a.effective_from', '<=', $until)
            ->where(fn ($q) => $q->whereNull('a.effective_until')->orWhere('a.effective_until', '>=', $from))
            ->where('h.status', 'ACTIVE')->where('h.is_active', true)->where('h.verification_status', 'VERIFIED');
    }
}
