<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Events\HmoDirectoryChanged;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Services\Outbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Merges one canonical organization into another (§13.7). Always an administrator's decision (`hmos.merge`, step-up), never taken from a
 * similarity score. In one transaction: both rows are locked in id order (two merges that touch the same organization queue up, and the
 * second sees it already MERGED), every child row is repointed, the source stays as a MERGED row, a redirect flattens any older chain, and
 * append-only merge history records who, why, the source row as it was and how many rows moved. Nothing is hard-deleted.
 *
 * A child row that would collide with a unique key at the destination stays on the source (still reachable through the redirect) and is
 * counted as skipped, except that a verified acceptance or accreditation is never lost to a weaker one: a destination row that is still
 * waiting, or verified for a shorter period, is ended (`replaced_*`) and the verified source row moves; a waiting row is only replaced by a
 * source row that is still in date. Of two waiting requests the one asking for the longer period is kept, in date or not. The same holds the other way round: a
 * lapsed verified destination row is ended and a source request still in date moves (`lapsed_replaced_by_waiting_request`, counted apart
 * because nothing there is verified yet). Any other clashing source row that waits for review, or has lapsed, is ended (`ended_*`) and moves with the
 * history, so nothing undecided stays on the merged organization. A verified row that loses passes on its `loa_required`. Every ended row is
 * recorded (accreditation event, or an audit entry for an acceptance). A skipped card still books: its organization is resolved through the
 * redirect. Two plans with the same code are different: the merge is refused until an administrator renames one, because moving
 * only some plans would leave acceptance rows pointing at the wrong organization.
 * Import records keep their original ids (they are history). Search documents of both organizations are rebuilt through the outbox.
 */
final class HmoMerger
{
    /** `a` is a verified row of the source, `x` the destination row on the same key that waits for review or is verified for a shorter period. */
    private const WEAKER = "a.hmo_id = ? AND x.hmo_id = ? AND a.verification_status = 'VERIFIED' AND (x.verification_status IN ('SELF_REPORTED', 'PENDING')
        OR (x.verification_status = 'VERIFIED' AND x.effective_until IS NOT NULL AND (a.effective_until IS NULL OR a.effective_until > x.effective_until)))";

    /** `a` is a source row that would clash at the destination and has nothing to lose: still waiting, or verified but lapsed (today bound). */
    private const STALE = "a.hmo_id = ? AND x.hmo_id = ? AND (a.verification_status IN ('SELF_REPORTED', 'PENDING')
        OR (a.verification_status = 'VERIFIED' AND a.effective_until < ?::date))";

    /** `x` is a lapsed verified row at the destination and `a` a source request still in date: the request must not be lost to it. */
    private const LAPSED = "a.hmo_id = ? AND x.hmo_id = ? AND x.verification_status = 'VERIFIED' AND x.effective_until < ?::date
        AND a.verification_status IN ('SELF_REPORTED', 'PENDING') AND (a.effective_until IS NULL OR a.effective_until >= ?::date)";

    /** Both wait for review and the source asks for a longer period (no end is the longest): the longer request is the one kept. */
    private const LONGER_REQUEST = "a.hmo_id = ? AND x.hmo_id = ? AND a.verification_status IN ('SELF_REPORTED', 'PENDING') AND x.verification_status IN ('SELF_REPORTED', 'PENDING')
        AND COALESCE(a.effective_until, 'infinity'::date) > COALESCE(x.effective_until, 'infinity'::date)";

    private const ACCREDITATION_KEY = 'a.clinic_location_id = x.clinic_location_id AND a.effective_from = x.effective_from';

    private const ACCEPTANCE_KEY = 'a.doctor_profile_id = x.doctor_profile_id AND a.hmo_plan_id IS NOT DISTINCT FROM x.hmo_plan_id AND a.clinic_location_id IS NOT DISTINCT FROM x.clinic_location_id
        AND a.consultation_type = x.consultation_type AND a.effective_from = x.effective_from';

    /** As ReviewRules::endedOn, with today bound: ended today, never before the row's own start. */
    private const END = "verification_status = 'EXPIRED', updated_at = now(),
        effective_until = GREATEST(effective_from, LEAST(COALESCE(effective_until, 'infinity'::date), ?::date))";

    public function __construct(
        private readonly HmoDuplicates $duplicates,
        private readonly HmoDirectory $directory,
        private readonly RecordsAudit $audit,
        private readonly Outbox $outbox,
    ) {}

    /** @return array{merge_id: string, source_hmo_id: string, destination_hmo_id: string, moved_counts: array<string, int>} */
    public function merge(User $admin, string $sourceId, string $destinationId, string $reason): array
    {
        if ($sourceId === $destinationId) {
            throw HmoRefused::field('destination_hmo_id', 'same_hmo', 'Choose a different organization to merge into.');
        }

        $result = HmoTransaction::run(function () use ($admin, $sourceId, $destinationId, $reason) {
            $ids = [$sourceId, $destinationId];
            sort($ids);
            $rows = DB::table('hmos')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $rows->get($sourceId);
            $destination = $rows->get($destinationId);
            if ($source === null) {
                throw HmoRefused::notFound('The organization');
            }
            if ($destination === null) {
                throw HmoRefused::field('destination_hmo_id', 'destination_not_found', 'The organization to merge into was not found.');
            }
            if ($source->status === 'MERGED') {
                throw new HmoRefused('source_already_merged', 'This organization was already merged into another.');
            }
            if ($destination->status !== 'ACTIVE') {
                throw HmoRefused::field('destination_hmo_id', 'destination_not_active', 'Choose an active organization to merge into.');
            }
            // Otherwise a merge would take a verified organization's patients out of the public directory (D-29).
            if ($source->verification_status === 'VERIFIED' && $destination->verification_status !== 'VERIFIED') {
                throw HmoRefused::field('destination_hmo_id', 'destination_not_verified', 'A verified organization can only be merged into another verified one.');
            }
            // New visits are refused for an organization the register no longer lists, so patients of a listed one are never moved into it.
            if ($source->regulatory_status !== 'NOT_LISTED' && $destination->regulatory_status === 'NOT_LISTED') {
                throw HmoRefused::field('destination_hmo_id', 'destination_not_on_register', 'The organization to merge into is not on the regulator\'s current list. Merge in the other direction, or correct its status first.');
            }
            $this->assertNoPlanCodeClash($sourceId, $destinationId);

            $mergeId = (string) Str::uuid7();
            $moved = $this->moveChildren($admin, $sourceId, $destinationId, $mergeId);
            $moved['skipped_source_name_alias'] = $this->keepSourceNameResolvable($source, $destination);
            $this->closeDuplicateCandidates($admin, $sourceId, $destinationId);

            $snapshot = (string) DB::selectOne('SELECT to_jsonb(h)::text AS j FROM hmos h WHERE h.id = ?', [$sourceId])?->j;
            DB::table('hmo_merge_history')->insert([
                'id' => $mergeId, 'source_hmo_id' => $sourceId, 'destination_hmo_id' => $destinationId, 'merged_by' => $admin->id, 'reason' => trim($reason),
                'moved_counts' => json_encode($moved), 'source_snapshot' => $snapshot, 'merged_at' => now(),
            ]);
            DB::table('hmo_redirects')->where('new_hmo_id', $sourceId)->update(['new_hmo_id' => $destinationId, 'updated_at' => now()]);
            DB::table('hmo_redirects')->insert(['old_hmo_id' => $sourceId, 'new_hmo_id' => $destinationId, 'hmo_merge_history_id' => $mergeId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('hmos')->where('id', $sourceId)->update(['status' => 'MERGED', 'merged_into_hmo_id' => $destinationId, 'is_active' => false, 'updated_by' => $admin->id, 'updated_at' => now()]);
            DB::table('hmos')->where('id', $destinationId)->update(['updated_by' => $admin->id, 'updated_at' => now()]);

            $this->audit->record('hmo.merged', 'hmo', $sourceId, ['destination_hmo_id' => $destinationId, 'reason' => trim($reason), 'moved_counts' => $moved, 'merge_id' => $mergeId]);
            // The source leaves the search index, the destination gains its aliases.
            $this->outbox->record(new HmoDirectoryChanged($sourceId));
            $this->outbox->record(new HmoDirectoryChanged($destinationId));

            return ['merge_id' => $mergeId, 'source_hmo_id' => $sourceId, 'destination_hmo_id' => $destinationId, 'moved_counts' => $moved];
        });

        // Outside the merge's locks: a new look at what the enlarged organization now resembles.
        // The merge is committed, so a failure here is reported, not returned: the daily scan catches up.
        try {
            HmoTransaction::run(fn () => $this->duplicates->scan($destinationId));
        } catch (Throwable $e) {
            report($e);
        }

        return $result;
    }

    private function assertNoPlanCodeClash(string $sourceId, string $destinationId): void
    {
        $clash = DB::table('hmo_plans as p')->join('hmo_plans as q', fn ($j) => $j->on('q.plan_code', '=', 'p.plan_code')->where('q.hmo_id', $destinationId))
            ->where('p.hmo_id', $sourceId)->whereNotNull('p.plan_code')->exists();
        if ($clash) {
            throw new HmoRefused('plan_code_conflict', 'Both organizations have a plan with the same code. Rename one of the plans first.');
        }
    }

    /** @return array<string, int> */
    private function moveChildren(User $admin, string $source, string $destination, string $mergeId): array
    {
        $now = now();
        $moved = [];
        foreach (['hmo_aliases', 'hmo_plans', 'hmo_services'] as $table) {
            $moved[$table] = DB::table($table)->where('hmo_id', $source)->update(['hmo_id' => $destination, 'updated_at' => $now]);
        }
        foreach (['hmo_clinic_accreditations', 'hmo_doctor_acceptance'] as $table) {
            // Rows a reviewer or the clinic is ending right now are waited for, so the comparison below sees their final status.
            DB::table($table)->whereIn('hmo_id', [$source, $destination])->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $today = now('Asia/Manila')->toDateString();
        $because = ['merge_id' => $mergeId, 'source_hmo_id' => $source, 'destination_hmo_id' => $destination];
        $moved['loa_required_kept_hmo_doctor_acceptance'] = $this->keepApprovalRule($source, $destination, $today, $because);
        $moved['replaced_longer_waiting_requests'] = $this->countLongerWaiting('hmo_clinic_accreditations', self::ACCREDITATION_KEY, $source, $destination, $today)
            + $this->countLongerWaiting('hmo_doctor_acceptance', self::ACCEPTANCE_KEY, $source, $destination, $today);

        $accredited = [$source, $destination, $today];
        $moved['replaced_hmo_clinic_accreditations'] = $this->endAccreditations($admin, 'x', "x.verification_status IN ('SELF_REPORTED', 'PENDING', 'VERIFIED')", self::ACCREDITATION_KEY, self::WEAKER, $accredited, $today,
            'Replaced in a merge by the verified accreditation of the merged organization.');
        $moved['replaced_hmo_doctor_acceptance'] = $this->endAcceptances('x', "x.verification_status NOT IN ('REJECTED', 'EXPIRED')", self::WEAKER, $accredited, $today, $because);
        $lapsed = [$source, $destination, $today, $today];
        $moved['lapsed_replaced_by_waiting_request'] = $this->endAccreditations($admin, 'x', "x.verification_status = 'VERIFIED'", self::ACCREDITATION_KEY, self::LAPSED, $lapsed, $today,
            'Lapsed, and replaced in a merge by the waiting request of the merged organization.')
            + $this->endAcceptances('x', "x.verification_status = 'VERIFIED'", self::LAPSED, $lapsed, $today, $because);
        // The part of `replaced_*` whose replacement is itself still waiting: nothing is verified there until a reviewer decides.
        $stillWaiting = $this->endAccreditations($admin, 'x', "x.verification_status IN ('SELF_REPORTED', 'PENDING')", self::ACCREDITATION_KEY, self::LONGER_REQUEST, [$source, $destination], $today,
            'Replaced in a merge by the request of the merged organization for a longer period.');
        $moved['replaced_hmo_clinic_accreditations'] += $stillWaiting;
        $stillWaitingAcceptances = $this->endAcceptances('x', "x.verification_status IN ('SELF_REPORTED', 'PENDING')", self::LONGER_REQUEST, [$source, $destination], $today, $because);
        $moved['replaced_hmo_doctor_acceptance'] += $stillWaitingAcceptances;
        $moved['replaced_by_waiting_request'] = $stillWaiting + $stillWaitingAcceptances;
        // Read after the replacements: a destination row just ended no longer clashes.
        $moved['ended_hmo_clinic_accreditations'] = $this->endAccreditations($admin, 'a', "x.verification_status IN ('PENDING', 'VERIFIED')", self::ACCREDITATION_KEY, self::STALE, [$source, $destination, $today], $today,
            'Ended in a merge: the organization it became already has a request or accreditation from the same date.');
        $moved['ended_hmo_doctor_acceptance'] = $this->endAcceptances('a', "x.verification_status NOT IN ('REJECTED', 'EXPIRED')", self::STALE, [$source, $destination, $today], $today, $because);
        $moved['hmo_clinic_accreditations'] = DB::affectingStatement(
            'UPDATE hmo_clinic_accreditations a SET hmo_id = ?, updated_at = now() WHERE a.hmo_id = ?
             AND (a.verification_status IN (\'REJECTED\', \'EXPIRED\') OR NOT EXISTS (SELECT 1 FROM hmo_clinic_accreditations x WHERE x.hmo_id = ? AND x.clinic_location_id = a.clinic_location_id
                 AND x.effective_from = a.effective_from AND x.verification_status IN (\'PENDING\', \'VERIFIED\')))',
            [$destination, $source, $destination],
        );
        $moved['skipped_hmo_clinic_accreditations'] = DB::table('hmo_clinic_accreditations')->where('hmo_id', $source)->count();
        $moved['hmo_submissions'] = DB::table('hmo_submissions')->where('resolved_hmo_id', $source)->update(['resolved_hmo_id' => $destination, 'updated_at' => $now]);

        $moved['hmo_memberships'] = DB::affectingStatement(
            'UPDATE hmo_memberships m SET hmo_id = ?, updated_at = now() WHERE m.hmo_id = ?
             AND (m.retired_at IS NOT NULL OR NOT EXISTS (SELECT 1 FROM hmo_memberships x WHERE x.patient_profile_id = m.patient_profile_id AND x.hmo_id = ? AND x.membership_number_hash = m.membership_number_hash AND x.retired_at IS NULL))',
            [$destination, $source, $destination],
        );
        $moved['hmo_doctor_acceptance'] = DB::affectingStatement(
            'UPDATE hmo_doctor_acceptance a SET hmo_id = ?, updated_at = now() WHERE a.hmo_id = ?
             AND (a.verification_status IN (\'REJECTED\', \'EXPIRED\') OR NOT EXISTS (SELECT 1 FROM hmo_doctor_acceptance x WHERE x.hmo_id = ? AND x.doctor_profile_id = a.doctor_profile_id AND x.hmo_plan_id IS NOT DISTINCT FROM a.hmo_plan_id
                 AND x.clinic_location_id IS NOT DISTINCT FROM a.clinic_location_id AND x.consultation_type = a.consultation_type AND x.effective_from = a.effective_from AND x.verification_status NOT IN (\'REJECTED\', \'EXPIRED\')))',
            [$destination, $source, $destination],
        );
        $moved['skipped_hmo_memberships'] = DB::table('hmo_memberships')->where('hmo_id', $source)->count();
        $moved['skipped_hmo_doctor_acceptance'] = DB::table('hmo_doctor_acceptance')->where('hmo_id', $source)->count();

        return $moved;
    }

    /** WEAKER replaces a waiting row only when the source row is still in date; it takes one binding more than the placeholders of the pair. */
    private function condition(string $condition): string
    {
        return $condition === self::WEAKER ? '('.self::WEAKER.") AND (x.verification_status = 'VERIFIED' OR a.effective_until IS NULL OR a.effective_until >= ?::date)" : $condition;
    }

    /**
     * Ends the rows of one side (`x` destination, `a` source) of the clashing pairs. Each keeps its place in the append-only history.
     *
     * @param  list<string>  $bindings  as the condition asks: source, destination and any dates
     */
    private function endAccreditations(User $admin, string $side, string $live, string $key, string $condition, array $bindings, string $today, string $reason): int
    {
        $rows = DB::select("SELECT DISTINCT {$side}.id, {$side}.verification_status FROM hmo_clinic_accreditations x JOIN hmo_clinic_accreditations a ON {$key} WHERE {$live} AND ".$this->condition($condition), $bindings);
        foreach ($rows as $row) {
            DB::update('UPDATE hmo_clinic_accreditations SET '.self::END.' WHERE id = ?', [$today, $row->id]);
            DB::table('hmo_accreditation_events')->insert(['hmo_clinic_accreditation_id' => $row->id, 'from_status' => $row->verification_status, 'to_status' => 'EXPIRED',
                'actor_id' => $admin->id, 'reason' => $reason]);
        }

        return count($rows);
    }

    /**
     * Acceptances have no event table: the audit entry is the only record of which row ended and who had verified it.
     *
     * @param  list<string>  $bindings  as the condition asks: source, destination and any dates
     * @param  array<string, string>  $because
     */
    private function endAcceptances(string $side, string $live, string $condition, array $bindings, string $today, array $because): int
    {
        $rows = DB::select("SELECT DISTINCT {$side}.id, {$side}.verification_status, {$side}.verified_by, {$side}.verified_at FROM hmo_doctor_acceptance x JOIN hmo_doctor_acceptance a ON ".self::ACCEPTANCE_KEY." WHERE {$live} AND ".$this->condition($condition), $bindings);
        foreach ($rows as $row) {
            DB::update('UPDATE hmo_doctor_acceptance SET verified_by = NULL, verified_at = NULL, '.self::END.' WHERE id = ?', [$today, $row->id]);
            $this->audit->record('hmo.acceptance_ended', 'hmo_doctor_acceptance', $row->id,
                ['from' => $row->verification_status, 'verified_by' => $row->verified_by, 'verified_at' => $row->verified_at, 'because' => 'merge', ...$because]);
        }

        return count($rows);
    }

    /**
     * Two verified rows on the same key, one of which will lose: if either needs an approval (LOA) reference, both do.
     *
     * @param  array<string, string>  $because
     */
    private function keepApprovalRule(string $source, string $destination, string $today, array $because): int
    {
        $rows = DB::select('SELECT DISTINCT t.id FROM hmo_doctor_acceptance x JOIN hmo_doctor_acceptance a ON '.self::ACCEPTANCE_KEY."
            JOIN hmo_doctor_acceptance t ON t.id IN (a.id, x.id) WHERE a.hmo_id = ? AND x.hmo_id = ? AND a.verification_status = 'VERIFIED' AND x.verification_status = 'VERIFIED'
            AND (a.loa_required IS TRUE OR x.loa_required IS TRUE) AND (a.effective_until IS NULL OR a.effective_until >= ?::date) AND (x.effective_until IS NULL OR x.effective_until >= ?::date)
            AND t.loa_required IS NOT TRUE", [$source, $destination, $today, $today]);
        foreach ($rows as $row) {
            DB::update('UPDATE hmo_doctor_acceptance SET loa_required = TRUE, updated_at = now() WHERE id = ?', [$row->id]);
            $this->audit->record('hmo.acceptance_loa_required_kept', 'hmo_doctor_acceptance', $row->id, $because);
        }

        return count($rows);
    }

    /**
     * Waiting rows, on either side, about to be ended although they asked for a longer period than the verified row that wins: the
     * administrator is told how many.
     */
    private function countLongerWaiting(string $table, string $key, string $source, string $destination, string $today): int
    {
        $count = 0;
        // [the verified winner, the waiting loser]: a source winner over a destination request, then the reverse.
        foreach ([['a', 'x'], ['x', 'a']] as [$winner, $loser]) {
            $row = DB::selectOne("SELECT count(DISTINCT {$loser}.id) AS n FROM {$table} x JOIN {$table} a ON {$key} WHERE a.hmo_id = ? AND x.hmo_id = ? AND {$winner}.verification_status = 'VERIFIED'
                AND {$loser}.verification_status IN ('SELF_REPORTED', 'PENDING') AND {$winner}.effective_until >= ?::date AND COALESCE({$loser}.effective_until, 'infinity'::date) > {$winner}.effective_until", [$source, $destination, $today]);
            $count += (int) $row?->n;
        }

        return $count;
    }

    /**
     * The merged organization's own name becomes a verified alias of the destination, so a patient typing the old name still finds it (levels 2
     * and 3), unless a third organization has that name. Returns 1 when the alias was left out for that reason.
     */
    private function keepSourceNameResolvable(\stdClass $source, \stdClass $destination): int
    {
        if ($source->normalized_name === $destination->normalized_name) {
            return 0;
        }
        if ($this->directory->namesAnother($source->canonical_name, $source->normalized_name, [$source->id, $destination->id])) {
            return 1;
        }
        DB::affectingStatement(
            "INSERT INTO hmo_aliases (id, hmo_id, alias_name, normalized_alias, alias_type, verification_status, source_reference, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'BRAND', 'VERIFIED', ?, now(), now()) ON CONFLICT (normalized_alias) WHERE verification_status = 'VERIFIED' DO NOTHING",
            [(string) Str::uuid7(), $destination->id, $source->canonical_name, $source->normalized_name, 'Merged organization '.$source->id],
        );

        return 0;
    }

    /** The reviewed pair is settled as the same organization; every other open pair of the merged row is dismissed (the destination is scanned again afterwards). */
    private function closeDuplicateCandidates(User $admin, string $source, string $destination): void
    {
        [$low, $high] = strcmp($source, $destination) < 0 ? [$source, $destination] : [$destination, $source];
        DB::table('hmo_duplicate_candidates')->where('source_hmo_id', $low)->where('candidate_hmo_id', $high)->where('review_status', 'OPEN')
            ->update(['relationship_type' => 'SAME_ORGANIZATION', 'review_status' => 'RESOLVED', 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
        DB::table('hmo_duplicate_candidates')->where('review_status', 'OPEN')->where(fn ($q) => $q->where('source_hmo_id', $source)->orWhere('candidate_hmo_id', $source))
            ->update(['review_status' => 'DISMISSED', 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
    }
}
