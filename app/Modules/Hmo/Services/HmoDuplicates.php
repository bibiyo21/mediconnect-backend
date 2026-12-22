<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Duplicate candidates between canonical organizations (§13.6, §13.7). Finding a pair only queues it for a person: nothing here merges,
 * renames or links organizations (§13.4). A pair exists once (unique key), and a decision on it, including NOT_DUPLICATE, is remembered:
 * a later scan never reopens it.
 */
final class HmoDuplicates
{
    /** What an administrator can say about a pair; UNKNOWN is the unreviewed state. */
    public const RELATIONSHIPS = ['SAME_ORGANIZATION', 'RELATED_BRAND', 'POSSIBLE_ALIAS', 'NOT_DUPLICATE'];

    public function __construct(private readonly RecordsAudit $audit) {}

    /** Queues every organization that looks like $hmoId (same match key, an alias equal to the other's name, or a similar name). Returns how many new pairs were queued. */
    public function scan(string $hmoId): int
    {
        $me = DB::table('hmos')->where('id', $hmoId)->where('status', '<>', 'MERGED')->first(['normalized_name', 'match_key']);
        if ($me === null) {
            return 0;
        }

        $rows = DB::select(
            "SELECT o.id, similarity(o.normalized_name, ?) AS sim, (o.match_key = ?) AS key_equal,
                EXISTS (SELECT 1 FROM hmo_aliases a WHERE a.verification_status = 'VERIFIED'
                    AND ((a.hmo_id = o.id AND a.normalized_alias = ?) OR (a.hmo_id = ? AND a.normalized_alias = o.normalized_name))) AS alias_equal
             FROM hmos o WHERE o.id <> ? AND o.status <> 'MERGED'",
            [$me->normalized_name, $me->match_key, $me->normalized_name, $hmoId, $hmoId],
        );

        $possible = (float) config('hmo.match.possible');
        $queued = 0;
        foreach ($rows as $row) {
            [$score, $reason] = match (true) {
                (bool) $row->key_equal => [1.0, 'match_key_equal'],
                (bool) $row->alias_equal => [1.0, 'alias_matches_name'],
                (float) $row->sim >= $possible => [(float) $row->sim, 'name_similarity'],
                default => [0.0, ''],
            };
            if ($reason === '') {
                continue;
            }
            [$low, $high] = strcmp($hmoId, (string) $row->id) < 0 ? [$hmoId, (string) $row->id] : [(string) $row->id, $hmoId];
            $queued += DB::affectingStatement(
                'INSERT INTO hmo_duplicate_candidates (id, source_hmo_id, candidate_hmo_id, similarity_score, match_reason, created_at) VALUES (?, ?, ?, ?, ?, now()) ON CONFLICT (source_hmo_id, candidate_hmo_id) DO NOTHING',
                [(string) Str::uuid7(), $low, $high, round($score, 3), $reason],
            );
        }

        return $queued;
    }

    /** Scans every organization (the daily sweep, which also catches two look-alikes created at the same moment). */
    public function scanAll(): int
    {
        $queued = 0;
        foreach (DB::table('hmos')->where('status', '<>', 'MERGED')->orderBy('id')->pluck('id') as $id) {
            $queued += $this->scan((string) $id);
        }

        return $queued;
    }

    /**
     * The review queue, oldest first, with both organizations' names.
     *
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function list(string $reviewStatus, int $perPage, int $page): LengthAwarePaginator
    {
        $base = DB::table('hmo_duplicate_candidates as d')->where('d.review_status', $reviewStatus);
        $total = (clone $base)->count();
        $items = $base->join('hmos as s', 's.id', '=', 'd.source_hmo_id')->join('hmos as c', 'c.id', '=', 'd.candidate_hmo_id')
            ->orderBy('d.created_at')->orderBy('d.id')->forPage($page, $perPage)
            ->get(['d.id', 'd.source_hmo_id', 'd.candidate_hmo_id', 'd.similarity_score', 'd.match_reason', 'd.relationship_type', 'd.review_status', 'd.reviewed_at', 'd.created_at',
                's.canonical_name as source_name', 's.status as source_status', 'c.status as candidate_status', 's.verification_status as source_verification', 'c.canonical_name as candidate_name', 'c.verification_status as candidate_verification'])
            ->all();

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /** Records an administrator's decision on one pair. Never merges. NOT_DUPLICATE dismisses the pair; every other answer resolves it. */
    public function classify(User $admin, string $candidateId, string $relationship, ?string $note): void
    {
        HmoTransaction::run(function () use ($admin, $candidateId, $relationship, $note) {
            $row = DB::table('hmo_duplicate_candidates')->where('id', $candidateId)->lockForUpdate()->first(['id', 'review_status']);
            if ($row === null) {
                throw HmoRefused::notFound('The duplicate candidate');
            }
            if ($row->review_status !== 'OPEN') {
                throw new HmoRefused('duplicate_already_reviewed', 'This pair was already reviewed.');
            }
            DB::table('hmo_duplicate_candidates')->where('id', $candidateId)->update([
                'relationship_type' => $relationship, 'review_status' => $relationship === 'NOT_DUPLICATE' ? 'DISMISSED' : 'RESOLVED',
                'reviewed_by' => $admin->id, 'reviewed_at' => now(),
            ]);
            $this->audit->record('hmo.duplicate_classified', 'hmo_duplicate_candidate', $candidateId, ['relationship_type' => $relationship, 'note' => $note]);
        });
    }
}
