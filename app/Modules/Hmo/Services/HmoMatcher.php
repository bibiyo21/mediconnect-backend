<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\DTOs\HmoMatchCandidate;
use App\Modules\Hmo\DTOs\HmoMatchResult;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Shared\Exceptions\InvalidValue;
use Illuminate\Support\Facades\DB;

/**
 * Matches a typed HMO name to canonical organizations (§13.2 to §13.4): deterministic levels first, fuzzy only when they find nothing.
 *
 *  1. exact canonical or legal name (case-insensitive)   2. exact verified alias   3. normalized name or match key equal
 *  4. fuzzy candidates by pg_trgm similarity of the normalized name (and verified aliases)   5. nothing close: manual review (new submission)
 *
 * Only ACTIVE, VERIFIED organizations are matched for patients (D-29): an unverified or merged row is never offered as an official HMO.
 * A deterministic level that finds more than one organization is ambiguous (two legal entities may share a key), so each is returned as
 * STRONG for confirmation and none as EXACT. Matching is read-only and never merges anything.
 */
final class HmoMatcher
{
    private const ACTIVE = "h.status = 'ACTIVE' AND h.is_active AND h.verification_status = 'VERIFIED'";

    public function __construct(private readonly HmoNameNormalizer $normalizer) {}

    public function match(string $input): HmoMatchResult
    {
        try {
            $name = $this->normalizer->normalize($input);
        } catch (InvalidValue) {
            throw HmoRefused::field('input', 'invalid_name', 'Enter the name of the HMO.');
        }
        $typed = mb_strtolower(trim($input));

        $levels = [
            [1, 'canonical_name', fn () => DB::select(
                'SELECT h.id, h.canonical_name AS name FROM hmos h WHERE '.self::ACTIVE.' AND (lower(btrim(h.canonical_name)) = ? OR lower(btrim(h.legal_name)) = ?)',
                [$typed, $typed],
            )],
            [2, 'verified_alias', fn () => DB::select(
                "SELECT DISTINCT h.id, h.canonical_name AS name FROM hmo_aliases a JOIN hmos h ON h.id = a.hmo_id WHERE a.verification_status = 'VERIFIED' AND a.normalized_alias = ? AND ".self::ACTIVE,
                [$name->normalizedName],
            )],
            [3, 'normalized_name', fn () => DB::select(
                'SELECT h.id, h.canonical_name AS name FROM hmos h WHERE '.self::ACTIVE.' AND (h.normalized_name = ? OR h.match_key = ?)',
                [$name->normalizedName, $name->matchKey],
            )],
        ];

        foreach ($levels as [$level, $reason, $find]) {
            /** @var list<object{id: string, name: string}> $rows */
            $rows = $find();
            if ($rows !== []) {
                $one = count($rows) === 1;

                return new HmoMatchResult($name, array_map(
                    fn ($row) => new HmoMatchCandidate((string) $row->id, (string) $row->name, $level, 1.0, $one ? HmoMatchCandidate::EXACT : HmoMatchCandidate::STRONG, $one ? $reason : "ambiguous_{$reason}"),
                    $rows,
                ), $one);
            }
        }

        return new HmoMatchResult($name, $this->fuzzy($name->normalizedName), false);
    }

    /** @return list<HmoMatchCandidate> */
    private function fuzzy(string $normalized): array
    {
        $weak = (float) config('hmo.match.weak');
        $rows = DB::select(
            'SELECT id, name, score, via FROM (
                SELECT h.id, h.canonical_name AS name,
                    GREATEST(similarity(h.normalized_name, ?), COALESCE((SELECT max(similarity(a.normalized_alias, ?)) FROM hmo_aliases a WHERE a.hmo_id = h.id AND a.verification_status = \'VERIFIED\'), 0)) AS score,
                    CASE WHEN similarity(h.normalized_name, ?) >= COALESCE((SELECT max(similarity(a.normalized_alias, ?)) FROM hmo_aliases a WHERE a.hmo_id = h.id AND a.verification_status = \'VERIFIED\'), 0) THEN \'name_similarity\' ELSE \'alias_similarity\' END AS via
                FROM hmos h WHERE '.self::ACTIVE.'
            ) scored WHERE score >= ? ORDER BY score DESC, name ASC, id ASC LIMIT ?',
            [$normalized, $normalized, $normalized, $normalized, $weak, (int) config('hmo.match.max_candidates')],
        );

        return array_values(array_map(fn ($row) => new HmoMatchCandidate((string) $row->id, (string) $row->name, 4, (float) $row->score, $this->band((float) $row->score), (string) $row->via), $rows));
    }

    public function band(float $score): string
    {
        return match (true) {
            $score >= (float) config('hmo.match.strong') => HmoMatchCandidate::STRONG,
            $score >= (float) config('hmo.match.possible') => HmoMatchCandidate::POSSIBLE,
            default => HmoMatchCandidate::WEAK,
        };
    }
}
