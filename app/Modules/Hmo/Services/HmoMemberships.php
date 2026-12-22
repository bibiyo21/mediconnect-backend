<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\ErasesPatientMemberships;
use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Models\HmoMembership;
use App\Modules\Hmo\ValueObjects\MembershipNumber;
use App\Modules\Patients\Models\Dependent;
use App\Modules\Patients\Models\PatientProfile;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A patient's own and authorized dependents' HMO memberships (§12.7). Anyone else's row is 404. The organization is locked FOR SHARE (the
 * submission too, while pending) before the membership is written, so a merge or an approval cannot strand it. A membership is retired,
 * never deleted. Numbers and member names never reach the audit log.
 */
final class HmoMemberships implements ErasesPatientMemberships
{
    private const CHECKED_FIELDS = ['membership_number', 'member_name', 'hmo_plan_id', 'valid_from', 'valid_until'];

    public function __construct(private readonly OrganizationLocks $locks, private readonly RecordsAudit $audit, private readonly HmoRedirects $redirects) {}

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function list(User $user, ?string $patientProfileId, int $perPage, int $page): LengthAwarePaginator
    {
        $profiles = $this->profileIds($user);
        if ($patientProfileId !== null) {
            if (! in_array($patientProfileId, $profiles, true)) {
                throw HmoRefused::notFound('The patient');
            }
            $profiles = [$patientProfileId];
        }
        $base = DB::table('hmo_memberships as m')->whereIn('m.patient_profile_id', $profiles)->whereNull('m.retired_at');
        $total = (clone $base)->count();
        $ids = $base->orderByDesc('m.created_at')->orderBy('m.id')->forPage($page, $perPage)->pluck('m.id')->all();

        return new LengthAwarePaginator($this->views($user, $ids), $total, $perPage, $page);
    }

    /**
     * @param  array{patient_profile_id: string, hmo_id?: string|null, hmo_submission_id?: string|null, hmo_plan_id?: string|null, membership_number: string, member_name: string, principal_member_id?: string|null, relationship_to_principal?: string|null, valid_from?: string|null, valid_until?: string|null}  $data
     */
    public function create(User $user, array $data): \stdClass
    {
        $profileId = $data['patient_profile_id'];
        if (! in_array($profileId, $this->profileIds($user), true)) {
            throw HmoRefused::notFound('The patient');
        }
        $number = MembershipNumber::from($data['membership_number']);
        $hmoId = $data['hmo_id'] ?? null;
        $submissionId = $data['hmo_submission_id'] ?? null;

        $id = $this->write(function () use ($user, $data, $profileId, $number, $hmoId, $submissionId) {
            $this->serialize($profileId);
            if ($hmoId !== null) {
                $this->locks->lockForUse($hmoId);
            } else {
                $this->lockOwnSubmission($user, (string) $submissionId);
            }
            if (DB::table('hmo_memberships')->where('patient_profile_id', $profileId)->whereNull('retired_at')->count() >= (int) config('hmo.limits.memberships_per_patient')) {
                throw new HmoRefused('membership_limit', 'This patient already has the most HMO cards that can be saved. Remove one first.');
            }

            $membership = new HmoMembership;
            $membership->id = (string) Str::uuid7();
            $membership->forceFill([
                'patient_profile_id' => $profileId, 'hmo_id' => $hmoId, 'hmo_submission_id' => $submissionId,
                'hmo_plan_id' => $data['hmo_plan_id'] ?? null, 'member_name_encrypted' => trim($data['member_name']),
                'principal_member_id' => $data['principal_member_id'] ?? null, 'relationship_to_principal' => $data['relationship_to_principal'] ?? null,
                'valid_from' => $data['valid_from'] ?? null, 'valid_until' => $data['valid_until'] ?? null, 'verification_status' => 'UNVERIFIED',
            ])->setMembershipNumber($number);
            $this->assertConsistent($user, $membership);
            $this->assertNotSaved($membership, $number);
            $membership->save();
            $this->audit->record('hmo.membership_created', 'hmo_membership', $membership->id, ['hmo_id' => $hmoId, 'hmo_submission_id' => $submissionId]);

            return $membership->id;
        });

        return $this->views($user, [$id])[0];
    }

    /** @param  array<string, mixed>  $data  only the keys sent; the organization and the patient cannot change. Any change returns the card to UNVERIFIED. */
    public function update(User $user, string $id, array $data): \stdClass
    {
        $number = isset($data['membership_number']) ? MembershipNumber::from((string) $data['membership_number']) : null;

        $this->write(function () use ($user, $id, $data, $number) {
            $membership = $this->lockOwn($user, $id);
            // A card an upcoming or open visit relies on stays as the clinic saw it. Ended visits keep their own copy on the check.
            if (array_intersect(array_keys($data), self::CHECKED_FIELDS) !== [] && $this->inUse($id)) {
                throw new HmoRefused('membership_in_use', 'This card is used by an upcoming visit whose coverage is being checked or was confirmed. Save a new card instead.');
            }
            foreach (['hmo_plan_id', 'principal_member_id', 'relationship_to_principal', 'valid_from', 'valid_until'] as $field) {
                if (array_key_exists($field, $data)) {
                    $membership->setAttribute($field, $data[$field]);
                }
            }
            if (isset($data['member_name'])) {
                $membership->setAttribute('member_name_encrypted', trim((string) $data['member_name']));
            }
            if ($number !== null) {
                $membership->setMembershipNumber($number);
                $this->assertNotSaved($membership, $number);
            }
            $this->assertConsistent($user, $membership, array_key_exists('hmo_plan_id', $data), array_key_exists('principal_member_id', $data));
            $membership->forceFill(['verification_status' => 'UNVERIFIED', 'verified_at' => null])->save();
            $this->audit->record('hmo.membership_updated', 'hmo_membership', $id, ['fields' => array_keys($data)]);
        });

        return $this->views($user, [$id])[0];
    }

    private function inUse(string $id): bool
    {
        return DB::table('hmo_coverage_checks as c')->leftJoin('appointments as a', 'a.id', '=', 'c.appointment_id')->leftJoin('walkin_queue_entries as e', 'e.id', '=', 'c.walkin_queue_entry_id')
            ->where('c.hmo_membership_id', $id)->whereNull('c.self_pay_fallback_consent_id')->whereIn('c.status', ['NOT_CHECKED', 'PENDING', 'VERIFIED', 'UNAVAILABLE'])
            ->where(fn ($live) => $live->whereIn('a.status', array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live()))
                ->orWhereIn('e.status', CoverageDecisions::OPEN_ENTRIES))
            ->exists();
    }

    public function retire(User $user, string $id): void
    {
        $this->write(function () use ($user, $id) {
            $this->lockOwn($user, $id)->forceFill(['retired_at' => now()])->save();
            $this->audit->record('hmo.membership_retired', 'hmo_membership', $id);
        });
    }

    public function erasePatientMemberships(string $patientProfileId): void
    {
        $ids = DB::table('hmo_memberships')->where('patient_profile_id', $patientProfileId)->orderBy('id')->pluck('id');
        // Checks before memberships: the order a coverage answer and a move lock them in.
        DB::table('hmo_coverage_checks')->whereIn('hmo_membership_id', $ids)->update(['loa_reference_encrypted' => null, 'notes_encrypted' => null, 'card_last4' => null, 'updated_at' => now()]);
        foreach ($ids as $id) {
            DB::table('hmo_memberships')->where('id', $id)->update([
                'membership_number_encrypted' => Crypt::encryptString('ERASED'), 'membership_number_hash' => hash('sha256', random_bytes(32)),
                'membership_number_last4' => null, 'member_name_encrypted' => Crypt::encryptString('Deleted Patient'),
                'retired_at' => DB::raw('COALESCE(retired_at, now())'), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * @param  \Closure(): mixed  $work
     */
    private function write(\Closure $work): mixed
    {
        try {
            return $this->locks->transaction($work);
        } catch (UniqueConstraintViolationException) {
            throw new HmoRefused('membership_exists', 'This card is already saved for this patient.');
        }
    }

    /** One patient's card writes run one at a time: the duplicate checks under a pending submission or an older key have no unique index. */
    private function serialize(string $patientProfileId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["hmo-membership:{$patientProfileId}"]);
    }

    /** Lock order: patient, organization or submission, then the membership row. */
    private function lockOwn(User $user, string $id): HmoMembership
    {
        $seen = DB::table('hmo_memberships')->where('id', $id)->whereIn('patient_profile_id', $this->profileIds($user))->whereNull('retired_at')->first();
        if ($seen === null) {
            throw HmoRefused::notFound('The membership');
        }
        $this->serialize((string) $seen->patient_profile_id);
        if ($seen->hmo_id !== null) {
            // A card stays editable and removable whatever later happens to the organization's listing.
            DB::table('hmos')->where('id', $seen->hmo_id)->sharedLock()->first();
        } else {
            DB::table('hmo_submissions')->where('id', $seen->hmo_submission_id)->sharedLock()->first();
        }
        $membership = HmoMembership::query()->whereKey($id)->whereNull('retired_at')->lockForUpdate()->first();
        if ($membership === null) {
            throw HmoRefused::notFound('The membership');
        }
        if ($membership->hmo_id !== $seen->hmo_id || $membership->hmo_submission_id !== $seen->hmo_submission_id) {
            throw HmoRefused::busy(); // moved by a merge or an approval while we waited
        }

        return $membership;
    }

    private function lockOwnSubmission(User $user, string $submissionId): void
    {
        $mine = DB::table('hmo_submission_submitters')->where('hmo_submission_id', $submissionId)->where('user_id', $user->id)->exists();
        $row = $mine ? DB::table('hmo_submissions')->where('id', $submissionId)->sharedLock()->first() : null;
        if ($row === null) {
            throw HmoRefused::field('hmo_submission_id', 'submission_not_found', 'The submission was not found.');
        }
        if (! in_array($row->status, ['PENDING_REVIEW', 'NEEDS_INFO'], true)) {
            throw new HmoRefused('submission_already_decided', 'This submission was already decided. Choose the organization instead.');
        }
    }

    private function assertConsistent(User $user, HmoMembership $m, bool $checkPlan = true, bool $checkPrincipal = true): void
    {
        // A card a merge had to leave behind belongs with the plans and cards of the organization the old one became.
        $hmoIds = $m->hmo_id === null ? [] : $this->redirects->group($m->hmo_id);
        $planId = $m->getAttribute('hmo_plan_id');
        if ($checkPlan && $planId !== null && ! DB::table('hmo_plans')->where('id', $planId)->where('hmo_id', $hmoIds === [] ? null : $hmoIds[0])->where('verification_status', 'VERIFIED')->exists()) {
            throw HmoRefused::field('hmo_plan_id', 'plan_not_found', 'Choose a verified plan of this organization.');
        }
        $from = $m->getAttribute('valid_from');
        $until = $m->getAttribute('valid_until');
        if ($from !== null && $until !== null && $until->lt($from)) {
            throw HmoRefused::field('valid_until', 'invalid_period', 'The end date is before the start date.');
        }
        $principal = $m->getAttribute('principal_member_id');
        if ($principal === null) {
            return;
        }
        if (in_array($m->getAttribute('relationship_to_principal'), [null, 'SELF'], true)) {
            throw HmoRefused::field('relationship_to_principal', 'relationship_required', 'Say how this member is related to the principal member.');
        }
        if ($checkPrincipal && ($principal === $m->id || ! DB::table('hmo_memberships')->where('id', $principal)->whereIn('patient_profile_id', $this->profileIds($user))
            ->whereNull('retired_at')->when($hmoIds === [], fn ($q) => $q->whereNull('hmo_id'), fn ($q) => $q->whereIn('hmo_id', $hmoIds))->where('hmo_submission_id', $m->hmo_submission_id)->exists())) {
            throw HmoRefused::field('principal_member_id', 'principal_not_found', 'Choose a saved card of the principal member under the same organization.');
        }
    }

    private function assertNotSaved(HmoMembership $m, MembershipNumber $number): void
    {
        $query = DB::table('hmo_memberships')->where('patient_profile_id', $m->patient_profile_id)->whereNull('retired_at')->where('id', '<>', $m->id)
            ->whereIn('membership_number_hash', $number->blindIndexes())->where('hmo_submission_id', $m->hmo_submission_id)
            // The same card under an organization that was merged into this one is the same card.
            ->when($m->hmo_id === null, fn ($q) => $q->whereNull('hmo_id'), fn ($q) => $q->whereIn('hmo_id', $this->redirects->group((string) $m->hmo_id)));
        if ($query->exists()) {
            throw new HmoRefused('membership_exists', 'This card is already saved for this patient.');
        }
    }

    /** @return list<string> the caller's own patient profile and authorized dependents */
    private function profileIds(User $user): array
    {
        $own = PatientProfile::where('user_id', $user->id)->value('id');
        if ($own === null) {
            return [];
        }

        return array_values([(string) $own, ...Dependent::authorized()->where('guardian_patient_profile_id', $own)->pluck('dependent_patient_profile_id')->all()]);
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<\stdClass> each a membership model with the names to show
     */
    private function views(User $user, array $ids): array
    {
        $models = HmoMembership::query()->whereIn('id', $ids)->get()->keyBy('id');
        // Shown under the organization a merged one became.
        $became = DB::table('hmo_redirects')->whereIn('old_hmo_id', $models->pluck('hmo_id')->filter())->pluck('new_hmo_id', 'old_hmo_id');
        $hmos = DB::table('hmos')->whereIn('id', $models->pluck('hmo_id')->filter()->map(fn ($id) => $became->get($id, $id)))
            ->get(['id', 'canonical_name', 'status', 'is_active', 'verification_status', 'regulatory_status'])->keyBy('id');
        $plans = DB::table('hmo_plans')->whereIn('id', $models->pluck('hmo_plan_id')->filter())->pluck('plan_name', 'id');
        // Only what this caller typed: another person's text for the same submission is not theirs to see.
        $typed = DB::table('hmo_submission_submitters')->where('user_id', $user->id)->whereIn('hmo_submission_id', $models->pluck('hmo_submission_id')->filter())->pluck('original_input', 'hmo_submission_id');

        $statuses = DB::table('hmo_submissions')->whereIn('id', $models->pluck('hmo_submission_id')->filter())->pluck('status', 'id');

        $out = [];
        foreach ($ids as $id) {
            /** @var HmoMembership $m */
            $m = $models->get($id);
            $hmo = $m->hmo_id === null ? null : $hmos->get($became->get($m->hmo_id, $m->hmo_id));
            $out[] = (object) [
                'membership' => $m,
                'hmo_id' => $hmo?->id,
                'hmo_name' => $hmo?->canonical_name,
                'hmo_regulator_not_listed' => $hmo?->regulatory_status === 'NOT_LISTED',
                'hmo_listed' => $hmo !== null && $hmo->status === 'ACTIVE' && $hmo->is_active && $hmo->verification_status === 'VERIFIED',
                'plan_name' => $m->getAttribute('hmo_plan_id') === null ? null : $plans->get($m->getAttribute('hmo_plan_id')),
                'submitted_name' => $m->hmo_submission_id === null ? null : $typed->get($m->hmo_submission_id),
                'submission_status' => $m->hmo_submission_id === null ? null : $statuses->get($m->hmo_submission_id),
            ];
        }

        return $out;
    }
}
