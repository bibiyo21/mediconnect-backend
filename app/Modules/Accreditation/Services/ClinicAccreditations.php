<?php

namespace App\Modules\Accreditation\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\Clinic;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Enums\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A clinic location's accreditation with an HMO (§12.9): submitted by the clinic with documents, verified by an administrator, every status
 * change appended to `hmo_accreditation_events`. Only verified, in-date rows are ever public (D-29). One location holds at most one waiting row per
 * organization and `hmo.limits.open_accreditations` in all, and gains at most `hmo.limits.accreditations_per_day` in 24 hours.
 */
final class ClinicAccreditations
{
    private const PERMISSION = 'hmos.manage_accreditation';

    private const COLUMNS = ['a.id', 'a.clinic_location_id', 'l.clinic_id', 'c.name as clinic_name', 'l.name as location_name', 'a.hmo_id', 'h.canonical_name as hmo_name', 'h.regulatory_status', 'a.accreditation_reference', 'a.effective_from', 'a.effective_until', 'a.verification_status'];

    public function __construct(private readonly OrganizationLocks $locks, private readonly ClinicAccess $clinics, private readonly RecordsAudit $audit) {}

    /** 404 unless the location belongs to the clinic; 403 without accreditation authority there. */
    public function authorize(User $user, string $clinicId, string $locationId): void
    {
        ClinicLocation::where('clinic_id', $clinicId)->findOrFail($locationId);
        if (! $this->clinics->allowsAtLocation($user, self::PERMISSION, $locationId)) {
            throw new AuthorizationException;
        }
    }

    /** @return list<\stdClass> verified, in date, listed organization, active clinic and location */
    public function published(string $clinicId): array
    {
        abort_unless(Clinic::query()->whereKey($clinicId)->where('status', 'ACTIVE')->exists(), 404, 'The clinic was not found.');
        $today = ReviewRules::today();

        return array_values($this->query()->where('l.clinic_id', $clinicId)->where('l.status', 'ACTIVE')->where('a.verification_status', 'VERIFIED')
            ->where('a.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('a.effective_until')->orWhere('a.effective_until', '>=', $today))
            ->where('h.status', 'ACTIVE')->where('h.is_active', true)->where('h.verification_status', 'VERIFIED')->get(self::COLUMNS)->all());
    }

    /** @return list<\stdClass> */
    public function forLocation(string $locationId): array
    {
        return $this->withDocuments(array_values($this->query()->where('a.clinic_location_id', $locationId)->get(self::COLUMNS)->all()));
    }

    /** @param  array{hmo_id: string, accreditation_reference?: string|null, effective_from: string, effective_until?: string|null}  $data */
    public function create(User $user, string $locationId, array $data): \stdClass
    {
        $id = (string) Str::uuid7();
        try {
            $this->locks->transaction(function () use ($user, $locationId, $data, $id) {
                // One location's submissions run one at a time, so parallel requests cannot pass the checks below. Taken before any row lock.
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["hmo-accreditation:{$locationId}"]);
                $this->assertWithinLimits($locationId, $data['hmo_id']);
                $this->locks->lockForUse($data['hmo_id']);
                DB::table('hmo_clinic_accreditations')->insert([
                    'id' => $id, 'clinic_location_id' => $locationId, 'hmo_id' => $data['hmo_id'], 'accreditation_reference' => $data['accreditation_reference'] ?? null,
                    'effective_from' => $data['effective_from'], 'effective_until' => $data['effective_until'] ?? null, 'verification_status' => 'PENDING',
                    'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->event($id, null, 'PENDING', $user, null);
                $this->audit->record('hmo.accreditation_submitted', 'hmo_clinic_accreditation', $id, ['hmo_id' => $data['hmo_id'], 'clinic_location_id' => $locationId]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new HmoRefused('accreditation_exists', 'This accreditation is already on record from that date.');
        }

        return $this->find($id);
    }

    private function assertWithinLimits(string $locationId, string $hmoId): void
    {
        $mine = DB::table('hmo_clinic_accreditations')->where('clinic_location_id', $locationId);
        $open = (clone $mine)->where('verification_status', 'PENDING');
        if ((clone $open)->where('hmo_id', $hmoId)->exists()) {
            throw new HmoRefused('accreditation_exists', 'An accreditation with this HMO is already waiting for review.');
        }
        if ($open->count() >= (int) config('hmo.limits.open_accreditations')) {
            throw new HmoRefused('open_accreditation_limit', 'This location already has the most HMO accreditations that can wait for review.');
        }
        if ($mine->whereRaw("created_at > now() - interval '24 hours'")->count() >= (int) config('hmo.limits.accreditations_per_day')) {
            throw new HmoRefused('daily_accreditation_limit', 'The daily limit for adding HMO accreditations for this location was reached. Try again tomorrow.', ErrorCode::DailyLimitReached);
        }
    }

    public function end(User $user, string $locationId, string $id): void
    {
        $this->locks->transaction(function () use ($user, $locationId, $id) {
            $row = $this->lock($id);
            if ($row->clinic_location_id !== $locationId) {
                throw HmoRefused::notFound('The accreditation');
            }
            if (in_array($row->verification_status, ['EXPIRED', 'REJECTED'], true)) {
                throw new HmoRefused('accreditation_closed', 'This accreditation has already ended.');
            }
            DB::table('hmo_clinic_accreditations')->where('id', $id)->update(['verification_status' => 'EXPIRED',
                'effective_until' => ReviewRules::endedOn($row->effective_from, $row->effective_until), 'updated_at' => now()]);
            $this->event($id, $row->verification_status, 'EXPIRED', $user, null);
            $this->audit->record('hmo.accreditation_ended', 'hmo_clinic_accreditation', $id);
        });
    }

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function queue(?string $status, int $perPage, int $page): LengthAwarePaginator
    {
        $base = $this->query()->where('a.verification_status', $status ?? 'PENDING')->reorder('a.created_at')->orderBy('a.id');
        $total = (clone $base)->count();

        return new LengthAwarePaginator($this->withDocuments(array_values($base->forPage($page, $perPage)->get(self::COLUMNS)->all())), $total, $perPage, $page);
    }

    public function show(string $id): \stdClass
    {
        $row = $this->find($id);
        $row->history = DB::table('hmo_accreditation_events')->where('hmo_clinic_accreditation_id', $id)->orderBy('id')->get(['from_status', 'to_status', 'actor_id', 'reason', 'occurred_at'])->all();

        return $row;
    }

    /**
     * VERIFIED or REJECTED (rejecting a verified one withdraws it). Verifying needs a clean document and none still being scanned, and the
     * clean ones are stamped as approved.
     */
    public function decide(User $admin, string $id, string $to, ?string $note): \stdClass
    {
        $seen = DB::table('hmo_clinic_accreditations')->where('id', $id)->first() ?? throw HmoRefused::notFound('The accreditation');
        $this->locks->transaction(function () use ($admin, $id, $to, $note, $seen) {
            // Rejecting or withdrawing stays possible after a merge, so a row left on the merged organization can be closed.
            $this->locks->lockForUse($seen->hmo_id, $to === 'VERIFIED', $to !== 'VERIFIED');
            $row = $this->lock($id);
            if ($row->hmo_id !== $seen->hmo_id) {
                throw HmoRefused::busy();
            }
            if (! in_array($row->verification_status, $to === 'VERIFIED' ? ['PENDING'] : ['PENDING', 'VERIFIED'], true)) {
                throw new HmoRefused('accreditation_already_decided', 'This accreditation cannot be changed from its current status.');
            }
            $documents = DB::table('hmo_accreditation_documents')->where('hmo_clinic_accreditation_id', $id)->lockForUpdate()->get();
            if ($row->created_by === $admin->id || $documents->contains('uploaded_by', $admin->id) || $this->clinics->isMemberAtLocation($admin, $row->clinic_location_id)) {
                throw ReviewRules::conflictOfInterest();
            }
            if ($to === 'VERIFIED') {
                if ($documents->where('scan_status', 'CLEAN')->isEmpty() || $documents->where('scan_status', 'PENDING_SCAN')->isNotEmpty()) {
                    throw new HmoRefused('documents_required', 'Verifying needs at least one scanned, clean document and none still being scanned.');
                }
                DB::table('hmo_accreditation_documents')->where('hmo_clinic_accreditation_id', $id)->where('scan_status', 'CLEAN')->update(['approved_by' => $admin->id, 'approved_at' => now(), 'updated_at' => now()]);
            }
            DB::table('hmo_clinic_accreditations')->where('id', $id)->update(['verification_status' => $to, 'updated_at' => now()]);
            $this->event($id, $row->verification_status, $to, $admin, $note);
            $this->audit->record($to === 'VERIFIED' ? 'hmo.accreditation_verified' : 'hmo.accreditation_rejected', 'hmo_clinic_accreditation', $id, ['from' => $row->verification_status]);
        });

        return $this->show($id);
    }

    public function find(string $id): \stdClass
    {
        $row = $this->query()->where('a.id', $id)->first(self::COLUMNS) ?? throw HmoRefused::notFound('The accreditation');

        return $this->withDocuments([$row])[0];
    }

    private function lock(string $id): \stdClass
    {
        return DB::table('hmo_clinic_accreditations')->where('id', $id)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The accreditation');
    }

    private function event(string $id, ?string $from, string $to, User $actor, ?string $reason): void
    {
        DB::table('hmo_accreditation_events')->insert(['hmo_clinic_accreditation_id' => $id, 'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor->id, 'reason' => $reason]);
    }

    /**
     * @param  list<\stdClass>  $rows
     * @return list<\stdClass>
     */
    private function withDocuments(array $rows): array
    {
        $documents = DB::table('hmo_accreditation_documents')->whereIn('hmo_clinic_accreditation_id', array_map(fn (\stdClass $r) => $r->id, $rows))
            ->orderBy('created_at')->orderBy('id')->get(['id', 'hmo_clinic_accreditation_id', 'document_type', 'scan_status', 'approved_at', 'created_at'])->groupBy('hmo_clinic_accreditation_id');
        foreach ($rows as $row) {
            $row->documents = $documents->get($row->id)?->all() ?? [];
            // The clinic is told why; who rejected it stays in the reviewer's history.
            $row->rejection_reason = $row->verification_status === 'REJECTED'
                ? DB::table('hmo_accreditation_events')->where('hmo_clinic_accreditation_id', $row->id)->where('to_status', 'REJECTED')->orderByDesc('id')->value('reason')
                : null;
        }

        return $rows;
    }

    private function query(): Builder
    {
        return DB::table('hmo_clinic_accreditations as a')->join('hmos as h', 'h.id', '=', 'a.hmo_id')->join('clinic_locations as l', 'l.id', '=', 'a.clinic_location_id')
            ->join('clinics as c', 'c.id', '=', 'l.clinic_id')
            ->orderBy('h.canonical_name')->orderBy('a.effective_from')->orderBy('a.id');
    }
}
