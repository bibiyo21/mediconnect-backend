<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Shared\Exceptions\InvalidValue;
use Illuminate\Support\Facades\DB;

/**
 * Compares register rows with the directory (§12.2). Matching is deterministic only, in this order: licence number, legal name, verified
 * alias, trade name. A shared suffix-free key or a similar name is never a match (§13.4); the row is NEW and the duplicate scan queues it.
 * Merge-aware: a row that only matches a merged-away organization, or the alias its merge left, points at the organization it became and proposes no change to it.
 */
final class HmoImportDiff
{
    public function __construct(private readonly HmoNameNormalizer $normalizer) {}

    /**
     * @param  list<array{legal_name: string, trade_name: string, license_number: string}>  $rows
     * @param  list<string>  $previouslyListed  organizations an earlier applied import of this source listed
     * @return list<array{row_number: int|null, raw: array<string, string>|null, name: string, legal_name: string, license: string|null, normalized: string|null, key: string|null, errors: list<string>, diff_type: string, matched_hmo_id: string|null}>
     */
    public function compare(array $rows, array $previouslyListed): array
    {
        $directory = $this->directory();
        $out = [];
        $seen = [];
        $used = [];
        $repeated = [];

        foreach ($rows as $i => $row) {
            $errors = [];
            $display = $row['trade_name'] !== '' ? $row['trade_name'] : $row['legal_name'];
            $legal = $this->normalize($row['legal_name']);
            $name = $this->normalize($display);
            // A leading formula character would run in a spreadsheet the name is later exported to.
            if ($legal === null || $name === null || mb_strlen($row['legal_name']) > 255 || mb_strlen($display) > 200
                || preg_match('/^[=+\-@]/', $row['legal_name']) === 1 || preg_match('/^[=+\-@]/', $display) === 1) {
                $errors[] = 'invalid_name';
            }
            if (mb_strlen($row['license_number']) > 64) {
                $errors[] = 'license_too_long';
            }

            [$ids, $throughMerge] = $this->match($directory, $row, $legal['normalized'] ?? null, $name['normalized'] ?? null);
            foreach ($ids as $id) {
                $seen[$id] = true;
            }
            $matched = count($ids) === 1 ? $ids[0] : null;
            if (count($ids) > 1) {
                $errors[] = 'ambiguous_match';
            }

            $diff = 'NEW';
            if ($matched !== null) {
                $diff = ! $throughMerge && $this->differs($directory['hmos'][$matched], $row) ? 'CHANGED' : 'UNCHANGED';
                if ($throughMerge) {
                    $errors[] = 'matched_through_merge';
                }
                // An import never brings a rejected organization back to VERIFIED; an administrator does that in the directory.
                if ($diff === 'CHANGED' && $directory['hmos'][$matched]->verification_status === 'REJECTED') {
                    $errors[] = 'organization_rejected';
                }
            }

            // Two rows for one organization, legal name or licence: neither can be applied.
            foreach (array_filter([
                // An old and a new name of one merged organization are not a repeat.
                $matched === null || $throughMerge ? null : 'id:'.$matched,
                $legal === null ? null : 'name:'.$legal['normalized'],
                $row['license_number'] === '' ? null : 'license:'.mb_strtolower($row['license_number']),
            ]) as $key) {
                if (isset($used[$key])) {
                    $repeated[$used[$key]] = $repeated[$i] = true;
                }
                $used[$key] = $i;
            }

            $out[$i] = [
                'row_number' => $i + 1, 'raw' => $row, 'name' => mb_substr($display, 0, 255), 'legal_name' => mb_substr($row['legal_name'], 0, 255),
                'license' => $row['license_number'] === '' ? null : mb_substr($row['license_number'], 0, 64),
                'normalized' => $name === null ? null : mb_substr($name['normalized'], 0, 255), 'key' => $name === null ? null : mb_substr($name['key'], 0, 255),
                'errors' => $errors, 'diff_type' => $diff, 'matched_hmo_id' => $matched,
            ];
        }

        $out = array_map(fn (array $r) => isset($repeated[$r['row_number'] - 1]) ? [...$r, 'errors' => [...$r['errors'], 'duplicate_in_file']] : $r, $out);

        foreach (array_unique($previouslyListed) as $id) {
            $id = $directory['redirects'][$id] ?? $id;
            $hmo = $directory['hmos'][$id] ?? null;
            if ($hmo === null || isset($seen[$id]) || $hmo->regulatory_status === 'NOT_LISTED') {
                continue;
            }
            $seen[$id] = true;
            $out[] = [
                'row_number' => null, 'raw' => null, 'name' => $hmo->canonical_name, 'legal_name' => $hmo->legal_name, 'license' => $hmo->ic_license_number,
                'normalized' => $hmo->normalized_name, 'key' => $hmo->match_key, 'errors' => [], 'diff_type' => 'REMOVED', 'matched_hmo_id' => $id,
            ];
        }

        return array_values($out);
    }

    /**
     * @param  array{hmos: array<string, \stdClass>, aliases: array<string, string>, redirects: array<string, string>, merged_names: array<string, true>}  $directory
     * @param  array{legal_name: string, trade_name: string, license_number: string}  $row
     * @return array{0: list<string>, 1: bool} the organizations matched at the first level that matches, and whether only merged-away rows matched
     */
    private function match(array $directory, array $row, ?string $legal, ?string $display): array
    {
        $license = mb_strtolower($row['license_number']);
        $levels = [
            fn (\stdClass $h) => $license !== '' && mb_strtolower(trim((string) $h->ic_license_number)) === $license,
            fn (\stdClass $h) => $legal !== null && ($h->normalized_legal === $legal || $h->normalized_name === $legal),
        ];
        foreach ($levels as $i => $level) {
            $found = $this->resolve($directory, array_filter($directory['hmos'], $level));
            if ($found[0] !== []) {
                // A licence that names one organization and a legal name that names another: nobody is picked.
                $other = $i === 0 ? $this->resolve($directory, array_filter($directory['hmos'], $levels[1]))[0] : [];
                if ($other !== [] && array_intersect($found[0], $other) === []) {
                    return [[...$found[0], ...$other], false];
                }

                return $found;
            }
            if ($i === 1) {
                foreach ([$legal, $display] as $alias) {
                    if ($alias !== null && isset($directory['aliases'][$alias])) {
                        return [[$directory['aliases'][$alias]], isset($directory['merged_names'][$alias])];
                    }
                }
            }
        }

        return $this->resolve($directory, array_filter($directory['hmos'], fn (\stdClass $h) => $display !== null && $h->normalized_name === $display));
    }

    /**
     * @param  array{hmos: array<string, \stdClass>, aliases: array<string, string>, redirects: array<string, string>, merged_names: array<string, true>}  $directory
     * @param  array<string, \stdClass>  $hits
     * @return array{0: list<string>, 1: bool}
     */
    private function resolve(array $directory, array $hits): array
    {
        $direct = array_filter($hits, fn (\stdClass $h) => $h->status !== 'MERGED');
        if ($direct !== []) {
            return [array_values(array_map(fn (\stdClass $h) => (string) $h->id, $direct)), false];
        }
        $ids = array_values(array_unique(array_map(fn (\stdClass $h) => $directory['redirects'][$h->id] ?? (string) $h->id, array_values($hits))));

        return [$ids, $ids !== []];
    }

    /** @param  array{legal_name: string, trade_name: string, license_number: string}  $row */
    private function differs(\stdClass $hmo, array $row): bool
    {
        return $hmo->legal_name !== $row['legal_name']
            || ($row['license_number'] !== '' && $hmo->ic_license_number !== $row['license_number'])
            || $hmo->regulatory_status !== 'WITH_CERTIFICATE_OF_AUTHORITY'
            || $hmo->verification_status !== 'VERIFIED';
    }

    /** @return array{hmos: array<string, \stdClass>, aliases: array<string, string>, redirects: array<string, string>, merged_names: array<string, true>} */
    private function directory(): array
    {
        $hmos = [];
        foreach (DB::table('hmos')->orderBy('id')->get(['id', 'canonical_name', 'legal_name', 'normalized_name', 'match_key', 'ic_license_number', 'regulatory_status', 'verification_status', 'status']) as $h) {
            $h->normalized_legal = $this->normalize((string) $h->legal_name)['normalized'] ?? null;
            $hmos[(string) $h->id] = $h;
        }

        $aliases = DB::table('hmo_aliases')->where('verification_status', 'VERIFIED')->pluck('hmo_id', 'normalized_alias')->map(fn ($id) => (string) $id)->all();
        $redirects = DB::table('hmo_redirects')->pluck('new_hmo_id', 'old_hmo_id')->map(fn ($id) => (string) $id)->all();
        // The alias a merge leaves behind is the merged organization's own name, now pointing where that organization went.
        $mergedNames = [];
        foreach ($redirects as $old => $new) {
            $name = $hmos[$old]->normalized_name ?? null;
            if ($name !== null && ($aliases[$name] ?? null) === $new) {
                $mergedNames[$name] = true;
            }
        }

        return ['hmos' => $hmos, 'aliases' => $aliases, 'redirects' => $redirects, 'merged_names' => $mergedNames];
    }

    /** @return array{normalized: string, key: string}|null */
    private function normalize(string $name): ?array
    {
        try {
            $n = $this->normalizer->normalize($name);
        } catch (InvalidValue) {
            return null;
        }

        return ['normalized' => $n->normalizedName, 'key' => $n->matchKey];
    }
}
