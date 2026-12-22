<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\OwnPendingSubmissions;
use App\Modules\Hmo\DTOs\HmoMatchResult;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Models\Hmo;
use App\Modules\Users\Models\User;
use App\Shared\Enums\ErrorCode;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Patient HMO submissions (§13.5). A name that matches no organization becomes a submission for an administrator; patients typing the same
 * match key collapse onto one open submission (scenario 7, enforced by the `uq_open_submission_key` unique index, not by this code), and each
 * keeps their own text. A submission is never approved or resolved automatically: only `hmos.verify` administrators decide, and a decision
 * is made under a row lock on the submission so two administrators (or an administrator and a new submitter) cannot both win.
 */
final class HmoSubmissions implements OwnPendingSubmissions
{
    private const OPEN = ['PENDING_REVIEW', 'NEEDS_INFO'];

    public function __construct(
        private readonly HmoMatcher $matcher,
        private readonly HmoDirectory $directory,
        private readonly HmoRedirects $redirects,
        private readonly RecordsAudit $audit,
    ) {}

    /**
     * A patient types an organization name. A single deterministic match (levels 1 to 3) is returned and nothing is stored; anything else
     * is stored as, or collapsed onto, an open submission (the fuzzy candidates are returned for the patient to confirm instead).
     * One account may hold `hmo.limits.open_submissions` open ones and add `hmo.limits.submissions_per_day` in 24 hours (409 past that).
     *
     * @return array{match: HmoMatchResult, submission: \stdClass|null, created: bool}
     */
    public function submit(User $user, string $input): array
    {
        $match = $this->matcher->match($input);
        if ($match->exact) {
            return ['match' => $match, 'submission' => null, 'created' => false];
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $result = HmoTransaction::run(fn () => $this->attach($user, $input, $match));
            if ($result !== null) {
                return ['match' => $match, 'submission' => $result[0], 'created' => $result[1]];
            }
        }

        throw HmoRefused::busy();
    }

    /** @return array{0: \stdClass, 1: bool}|null null when the open submission closed while we looked: the caller tries again */
    private function attach(User $user, string $input, HmoMatchResult $match): ?array
    {
        $text = trim($input);
        // Serializes one account's submissions, so parallel requests cannot pass the limits below. Taken before any row lock.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["hmo-submit:{$user->id}"]);
        $id = (string) Str::uuid7();
        $inserted = DB::affectingStatement(
            "INSERT INTO hmo_submissions (id, submitted_name, normalized_name, match_key, submitted_by_user_id, status, submitter_count, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'PENDING_REVIEW', 1, now(), now()) ON CONFLICT (match_key) WHERE status IN ('PENDING_REVIEW', 'NEEDS_INFO') DO NOTHING",
            [$id, $text, $match->normalized->normalizedName, $match->normalized->matchKey, $user->id],
        ) === 1;

        $row = $inserted
            ? DB::table('hmo_submissions')->where('id', $id)->lockForUpdate()->first()
            : DB::table('hmo_submissions')->where('match_key', $match->normalized->matchKey)->whereIn('status', self::OPEN)->lockForUpdate()->first();
        if ($row === null) {
            return null;
        }

        $joined = DB::affectingStatement(
            'INSERT INTO hmo_submission_submitters (hmo_submission_id, user_id, original_input, created_at) VALUES (?, ?, ?, now()) ON CONFLICT (hmo_submission_id, user_id) DO NOTHING',
            [$row->id, $user->id, $text],
        ) === 1;
        if ($joined) {
            // Counted with the new row included; a refusal rolls the whole submission back.
            $this->assertWithinLimits($user);
        }
        if ($joined && ! $inserted) {
            // Counted from the rows themselves, under the submission's lock, so the number cannot drift.
            DB::update('UPDATE hmo_submissions SET submitter_count = (SELECT count(*) FROM hmo_submission_submitters WHERE hmo_submission_id = ?), updated_at = now() WHERE id = ?', [$row->id, $row->id]);
        }
        if ($joined) {
            $this->audit->record($inserted ? 'hmo.submission_created' : 'hmo.submission_joined', 'hmo_submission', (string) $row->id);
        }

        $submission = (object) (array) DB::table('hmo_submissions')->where('id', $row->id)->first();
        // The caller's own date: when somebody else first sent the name is not theirs to see.
        $submission->created_at = DB::table('hmo_submission_submitters')->where('hmo_submission_id', $row->id)->where('user_id', $user->id)->value('created_at');

        return [$submission, $inserted];
    }

    private function assertWithinLimits(User $user): void
    {
        $mine = DB::table('hmo_submission_submitters as t')->join('hmo_submissions as s', 's.id', '=', 't.hmo_submission_id')->where('t.user_id', $user->id);
        if ((clone $mine)->whereIn('s.status', self::OPEN)->count() > (int) config('hmo.limits.open_submissions')) {
            throw new HmoRefused('open_submission_limit', 'You already have the most HMO names that can wait for review. Wait for a decision before sending another.');
        }
        if ($mine->whereRaw("t.created_at > now() - interval '24 hours'")->count() > (int) config('hmo.limits.submissions_per_day')) {
            throw new HmoRefused('daily_submission_limit', 'You reached the daily limit for sending HMO names. Try again tomorrow.', ErrorCode::DailyLimitReached);
        }
    }

    /**
     * The patient's own submissions with their own text, newest first. Nobody else's submission or text is ever returned here.
     *
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function listOwn(User $user, int $perPage, int $page): LengthAwarePaginator
    {
        $base = DB::table('hmo_submission_submitters as t')->join('hmo_submissions as s', 's.id', '=', 't.hmo_submission_id')->where('t.user_id', $user->id);
        $total = (clone $base)->count();
        $items = $base->leftJoin('hmos as h', 'h.id', '=', 's.resolved_hmo_id')->orderByDesc('t.created_at')->orderBy('s.id')->forPage($page, $perPage)
            ->get(['s.id', 't.original_input', 's.status as status', 's.resolved_hmo_id', 'h.canonical_name as resolved_name', 's.created_at'])->all();

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    public function pendingFor(string $userId, string $text, int $limit): array
    {
        $rows = DB::table('hmo_submission_submitters as t')->join('hmo_submissions as s', 's.id', '=', 't.hmo_submission_id')
            ->where('t.user_id', $userId)->whereIn('s.status', self::OPEN)
            ->when($text !== '', fn ($q) => $q->whereRaw('f_unaccent(lower(t.original_input)) LIKE f_unaccent(?)', ['%'.addcslashes(mb_strtolower($text), '%_\\').'%']))
            ->orderByDesc('t.created_at')->orderBy('s.id')->limit($limit)->get(['s.id', 't.original_input']);

        return array_values($rows->map(fn (\stdClass $r): array => ['id' => (string) $r->id, 'submitted_name' => (string) $r->original_input])->all());
    }

    /**
     * The administrators' queue. `candidates` are suggestions for the decision, matched on the first submitter's text.
     *
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function listAll(?string $status, int $perPage, int $page): LengthAwarePaginator
    {
        $base = DB::table('hmo_submissions as s')->whereIn('s.status', $status === null ? self::OPEN : [$status]);
        $total = (clone $base)->count();
        $items = $base->leftJoin('hmos as h', 'h.id', '=', 's.resolved_hmo_id')->orderBy('s.created_at')->orderBy('s.id')->forPage($page, $perPage)
            ->get(['s.id', 's.submitted_name', 's.normalized_name', 's.match_key', 's.status', 's.submitter_count', 's.resolved_hmo_id', 'h.canonical_name as resolved_name', 's.reviewed_by', 's.reviewed_at', 's.created_at'])->all();
        foreach ($items as $item) {
            $item->candidates = $item->status === 'PENDING_REVIEW' || $item->status === 'NEEDS_INFO' ? array_map(fn ($c) => $c->toArray(), $this->matcher->match((string) $item->submitted_name)->candidates) : [];
        }

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /**
     * Creates the organization this submission asked for and verifies it. Refused when the name already matches exactly one organization.
     *
     * @param  array{canonical_name: string, legal_name?: string|null, organization_type: string, regulatory_status: string, ic_license_number?: string|null, source_reference: string, source_date?: string|null}  $data
     * @return array{hmo: Hmo, memberships_moved: int, memberships_skipped: int}
     */
    public function approve(User $admin, string $submissionId, array $data, ?string $note): array
    {
        return HmoTransaction::run(function () use ($admin, $submissionId, $data, $note) {
            $submission = $this->lockOpen($submissionId);
            if ($this->matcher->match((string) $submission->submitted_name)->exact) {
                throw new HmoRefused('matches_existing_hmo', 'This name already matches a verified organization. Resolve the submission to it instead.');
            }
            $hmo = $this->directory->create($admin, $data, true);

            return $this->close($admin, $submission, 'APPROVED_NEW', $hmo->id, $note, 'hmo.submission_approved');
        });
    }

    /**
     * Points the submission (and the memberships saved under it) at an existing, verified organization. A merged id resolves to where it went.
     *
     * @return array{hmo: Hmo, memberships_moved: int, memberships_skipped: int}
     */
    public function resolve(User $admin, string $submissionId, string $hmoId, ?string $note): array
    {
        return HmoTransaction::run(function () use ($admin, $submissionId, $hmoId, $note) {
            $submission = $this->lockOpen($submissionId);
            $targetId = $this->redirects->resolve($hmoId)['id'];
            // A shared lock: a merge of this organization waits until the memberships are moved.
            $target = Hmo::query()->whereKey($targetId)->sharedLock()->first();
            if ($target === null) {
                throw HmoRefused::notFound('The organization');
            }
            if ($target->status !== 'ACTIVE' || ! $target->is_active || $target->verification_status !== 'VERIFIED') {
                throw HmoRefused::field('hmo_id', 'hmo_not_verified', 'Choose an active, verified organization.');
            }

            return $this->close($admin, $submission, 'RESOLVED_TO_EXISTING', $target->id, $note, 'hmo.submission_resolved');
        });
    }

    public function reject(User $admin, string $submissionId, string $note): void
    {
        HmoTransaction::run(function () use ($admin, $submissionId, $note) {
            $this->closeWithout($admin, $this->lockOpen($submissionId), 'REJECTED', $note, 'hmo.submission_rejected');
        });
    }

    public function requestInfo(User $admin, string $submissionId, string $note): void
    {
        HmoTransaction::run(function () use ($admin, $submissionId, $note) {
            $this->closeWithout($admin, $this->lockOpen($submissionId), 'NEEDS_INFO', $note, 'hmo.submission_info_requested');
        });
    }

    private function lockOpen(string $id): \stdClass
    {
        $row = DB::table('hmo_submissions')->where('id', $id)->lockForUpdate()->first();
        if ($row === null) {
            throw HmoRefused::notFound('The submission');
        }
        if (! in_array($row->status, self::OPEN, true)) {
            throw new HmoRefused('submission_already_decided', 'This submission was already decided.', fieldErrors: ['current_status' => [(string) $row->status]]);
        }

        return $row;
    }

    private function closeWithout(User $admin, \stdClass $submission, string $status, string $note, string $action): void
    {
        DB::table('hmo_submissions')->where('id', $submission->id)->update(['status' => $status, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now()]);
        $this->audit->record($action, 'hmo_submission', (string) $submission->id, ['from' => $submission->status, 'to' => $status]);
    }

    /** @return array{hmo: Hmo, memberships_moved: int, memberships_skipped: int} */
    private function close(User $admin, \stdClass $submission, string $status, string $hmoId, ?string $note, string $action): array
    {
        DB::table('hmo_submissions')->where('id', $submission->id)->update([
            'status' => $status, 'resolved_hmo_id' => $hmoId, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now(),
        ]);
        // A patient who already has this very card under the organization keeps that one; the pending copy stays visible under the submission.
        $moved = DB::affectingStatement(
            'UPDATE hmo_memberships m SET hmo_id = ?, hmo_submission_id = NULL, updated_at = now() WHERE m.hmo_submission_id = ?
             AND (m.retired_at IS NOT NULL OR (
                 NOT EXISTS (SELECT 1 FROM hmo_memberships x WHERE x.patient_profile_id = m.patient_profile_id AND x.hmo_id = ? AND x.membership_number_hash = m.membership_number_hash AND x.retired_at IS NULL)
                 AND NOT EXISTS (SELECT 1 FROM hmo_memberships y WHERE y.hmo_submission_id = m.hmo_submission_id AND y.patient_profile_id = m.patient_profile_id AND y.membership_number_hash = m.membership_number_hash AND y.retired_at IS NULL AND y.id < m.id)))',
            [$hmoId, $submission->id, $hmoId],
        );
        $skipped = DB::table('hmo_memberships')->where('hmo_submission_id', $submission->id)->count();
        $this->audit->record($action, 'hmo_submission', (string) $submission->id, ['from' => $submission->status, 'to' => $status, 'hmo_id' => $hmoId, 'memberships_moved' => $moved, 'memberships_skipped' => $skipped]);

        return ['hmo' => Hmo::query()->findOrFail($hmoId), 'memberships_moved' => $moved, 'memberships_skipped' => $skipped];
    }
}
