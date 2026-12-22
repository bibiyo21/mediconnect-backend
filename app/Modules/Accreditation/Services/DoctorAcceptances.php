<?php

namespace App\Modules\Accreditation\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which HMOs a doctor accepts, per location and consultation type (§12.8). The doctor, or a clinic manager for in-person work at their own
 * location, submits a row; it is shown to nobody else until an administrator who did not submit it verifies it (D-29).
 */
final class DoctorAcceptances
{
    private const PERMISSION = 'hmos.manage_accreditation';

    private const COLUMNS = ['a.id', 'a.doctor_profile_id', 'a.hmo_id', 'h.canonical_name as hmo_name', 'a.hmo_plan_id', 'p.plan_name', 'a.clinic_location_id', 'a.consultation_type', 'a.effective_from', 'a.effective_until', 'a.loa_required', 'a.verification_status', 'a.verified_at', 'a.review_note'];

    public function __construct(private readonly OrganizationLocks $locks, private readonly ClinicAccess $clinics, private readonly RecordsAudit $audit) {}

    /** @return list<\stdClass> verified and in date only; an ACTIVE doctor at a location where they practise now */
    public function published(string $doctorId): array
    {
        abort_unless(DoctorProfile::query()->whereKey($doctorId)->where('onboarding_status', 'ACTIVE')->exists(), 404, 'The doctor was not found.');
        $today = ReviewRules::today();

        return array_values($this->query()->where('a.doctor_profile_id', $doctorId)->where('a.verification_status', 'VERIFIED')
            ->where('a.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('a.effective_until')->orWhere('a.effective_until', '>=', $today))
            ->where('h.status', 'ACTIVE')->where('h.is_active', true)->where('h.verification_status', 'VERIFIED')
            // A plan-only acceptance says nothing public until the plan itself is verified.
            ->where(fn ($q) => $q->whereNull('a.hmo_plan_id')->orWhere('p.verification_status', 'VERIFIED'))
            ->where(fn ($q) => $q->whereNull('a.clinic_location_id')->orWhereExists(fn ($s) => $s->from('doctor_clinic_assignments as d')
                ->join('clinic_locations as l', 'l.id', '=', 'd.clinic_location_id')->whereColumn('d.clinic_location_id', 'a.clinic_location_id')
                ->whereColumn('d.doctor_profile_id', 'a.doctor_profile_id')->where('d.status', 'ACTIVE')->where('l.status', 'ACTIVE')))
            ->get(self::COLUMNS)->all());
    }

    /**
     * Every row with its status: all of them for the doctor or a global role, a clinic manager's own locations otherwise.
     *
     * @return list<\stdClass>
     */
    public function records(User $user, string $doctorId): array
    {
        $doctor = $this->doctor($doctorId);
        $rows = $this->query()->where('a.doctor_profile_id', $doctorId)->get(self::COLUMNS)->all();
        if ($doctor->user_id === $user->id) {
            return array_values($rows);
        }
        $visible = array_values(array_filter($rows, fn (\stdClass $r) => $r->clinic_location_id !== null && $this->clinics->allowsAtLocation($user, self::PERMISSION, $r->clinic_location_id)));
        $standing = $visible !== [] || DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $doctorId)->pluck('clinic_location_id')
            ->contains(fn ($location) => $this->clinics->allowsAtLocation($user, self::PERMISSION, (string) $location));
        if (! $standing) {
            throw new AuthorizationException;
        }

        return $visible;
    }

    /**
     * @param  array{hmo_id: string, hmo_plan_id?: string|null, clinic_location_id?: string|null, consultation_type: string, effective_from: string, effective_until?: string|null, loa_required?: bool|null}  $data
     */
    public function create(User $user, string $doctorId, array $data): \stdClass
    {
        $doctor = $this->doctor($doctorId);
        $location = $data['clinic_location_id'] ?? null;
        $self = $this->authorize($user, $doctor, $location);
        if ($location !== null && ! DB::table('doctor_clinic_assignments')->where('doctor_profile_id', $doctorId)->where('clinic_location_id', $location)->where('status', 'ACTIVE')->exists()) {
            throw HmoRefused::field('clinic_location_id', 'not_assigned', 'The doctor has no active assignment at this location.');
        }
        $id = (string) Str::uuid7();

        try {
            $this->locks->transaction(function () use ($user, $doctorId, $data, $location, $self, $id) {
                $this->locks->lockForUse($data['hmo_id']);
                $plan = $data['hmo_plan_id'] ?? null;
                if ($plan !== null && ! DB::table('hmo_plans')->where('id', $plan)->where('hmo_id', $data['hmo_id'])->where('verification_status', 'VERIFIED')->exists()) {
                    throw HmoRefused::field('hmo_plan_id', 'plan_not_found', 'Choose a verified plan of this organization.');
                }
                $status = $self ? 'SELF_REPORTED' : 'PENDING';
                DB::table('hmo_doctor_acceptance')->insert([
                    'id' => $id, 'doctor_profile_id' => $doctorId, 'hmo_id' => $data['hmo_id'], 'hmo_plan_id' => $plan, 'clinic_location_id' => $location,
                    'consultation_type' => $data['consultation_type'], 'effective_from' => $data['effective_from'], 'effective_until' => $data['effective_until'] ?? null,
                    'loa_required' => $data['loa_required'] ?? null, 'verification_status' => $status, 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->record('hmo.acceptance_submitted', 'hmo_doctor_acceptance', $id, ['doctor_profile_id' => $doctorId, 'hmo_id' => $data['hmo_id'], 'status' => $status]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new HmoRefused('acceptance_exists', 'This acceptance is already on record from that date.');
        }

        return $this->find($id);
    }

    /** The doctor or clinic stops accepting: the row is kept as EXPIRED. */
    public function end(User $user, string $doctorId, string $id): void
    {
        $doctor = $this->doctor($doctorId);
        $this->locks->transaction(function () use ($user, $doctor, $id) {
            $row = DB::table('hmo_doctor_acceptance')->where('id', $id)->where('doctor_profile_id', $doctor->id)->lockForUpdate()->first()
                ?? throw HmoRefused::notFound('The acceptance');
            $this->authorize($user, $doctor, $row->clinic_location_id);
            if (in_array($row->verification_status, ['EXPIRED', 'REJECTED'], true)) {
                throw new HmoRefused('acceptance_closed', 'This acceptance has already ended.');
            }
            DB::table('hmo_doctor_acceptance')->where('id', $id)->update(['verification_status' => 'EXPIRED', 'verified_by' => null, 'verified_at' => null,
                'effective_until' => ReviewRules::endedOn($row->effective_from, $row->effective_until), 'updated_at' => now()]);
            $this->audit->record('hmo.acceptance_ended', 'hmo_doctor_acceptance', $id, ['from' => $row->verification_status]);
        });
    }

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function queue(?string $status, int $perPage, int $page): LengthAwarePaginator
    {
        $base = $this->query()->whereIn('a.verification_status', $status === null ? ['SELF_REPORTED', 'PENDING'] : [$status]);
        $total = (clone $base)->count();

        return new LengthAwarePaginator($base->forPage($page, $perPage)->get(self::COLUMNS)->all(), $total, $perPage, $page);
    }

    /** VERIFIED or REJECTED. Rejecting a verified row withdraws it. */
    public function decide(User $admin, string $id, bool $verify, ?string $note): \stdClass
    {
        $seen = DB::table('hmo_doctor_acceptance')->where('id', $id)->first() ?? throw HmoRefused::notFound('The acceptance');
        $this->locks->transaction(function () use ($admin, $id, $verify, $note, $seen) {
            $this->locks->lockForUse($seen->hmo_id, $verify);
            $decision = $verify
                ? ['verification_status' => 'VERIFIED', 'verified_by' => $admin->id, 'verified_at' => now()]
                : ['verification_status' => 'REJECTED', 'verified_by' => null, 'verified_at' => null];
            $action = $verify ? 'hmo.acceptance_verified' : 'hmo.acceptance_rejected';
            $row = DB::table('hmo_doctor_acceptance')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || $row->hmo_id !== $seen->hmo_id) {
                throw HmoRefused::busy();
            }
            $from = $verify ? ['SELF_REPORTED', 'PENDING'] : ['SELF_REPORTED', 'PENDING', 'VERIFIED'];
            if (! in_array($row->verification_status, $from, true)) {
                throw new HmoRefused('acceptance_already_decided', 'This acceptance cannot be changed from its current status.');
            }
            $doctorUser = DoctorProfile::query()->whereKey($row->doctor_profile_id)->value('user_id');
            if ($row->created_by === $admin->id || $doctorUser === $admin->id || ($row->clinic_location_id !== null && $this->clinics->isMemberAtLocation($admin, $row->clinic_location_id))) {
                throw ReviewRules::conflictOfInterest();
            }
            DB::table('hmo_doctor_acceptance')->where('id', $id)->update([...$decision, 'review_note' => $note, 'updated_at' => now()]);
            $this->audit->record($action, 'hmo_doctor_acceptance', $id, ['from' => $row->verification_status]);
        });

        return $this->find($id);
    }

    /** True when the caller is the doctor. Otherwise they need clinic authority over an in-person row's location. */
    private function authorize(User $user, DoctorProfile $doctor, ?string $locationId): bool
    {
        if ($doctor->user_id === $user->id) {
            return true;
        }
        if ($locationId === null || ! $this->clinics->allowsAtLocation($user, self::PERMISSION, $locationId)) {
            throw new AuthorizationException;
        }

        return false;
    }

    private function doctor(string $id): DoctorProfile
    {
        return DoctorProfile::query()->find($id) ?? throw HmoRefused::notFound('The doctor');
    }

    private function find(string $id): \stdClass
    {
        return $this->query()->where('a.id', $id)->first(self::COLUMNS) ?? throw HmoRefused::notFound('The acceptance');
    }

    private function query(): Builder
    {
        return DB::table('hmo_doctor_acceptance as a')->join('hmos as h', 'h.id', '=', 'a.hmo_id')->leftJoin('hmo_plans as p', 'p.id', '=', 'a.hmo_plan_id')
            ->orderBy('h.canonical_name')->orderBy('a.effective_from')->orderBy('a.id');
    }
}
