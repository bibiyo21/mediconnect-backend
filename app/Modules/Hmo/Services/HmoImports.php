<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Users\Models\User;
use App\Shared\Contracts\MalwareScanner;
use App\Shared\Enums\ErrorCode;
use App\Shared\Malware\ScannerUnavailable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Official register import (§12.2): an uploaded CSV is staged and compared, a person decides every NEW, CHANGED and REMOVED row, and only
 * an explicit apply writes to the directory (through HmoDirectory, so audit, duplicate scan and search events are the usual ones).
 * Nothing is deleted or deactivated: REMOVED only marks the organization NOT_LISTED. One advisory lock serializes every import write.
 */
final class HmoImports
{
    private const ACTIONABLE = ['NEW', 'CHANGED', 'REMOVED'];

    /** Fingerprint of an organization as a reviewer saw it. Content, not only `updated_at`, which has whole seconds and can tie. */
    private const VERSION = "encode(sha256(convert_to(jsonb_build_array(h.canonical_name, h.legal_name, h.organization_type, h.ic_license_number, h.regulatory_status, h.verification_status, h.status, h.source_reference, h.source_date, h.updated_at)::text, 'UTF8')), 'hex')";

    public function __construct(
        private readonly HmoImportCsv $csv,
        private readonly HmoImportDiff $diff,
        private readonly HmoDirectory $directory,
        private readonly MalwareScanner $scanner,
        private readonly RecordsAudit $audit,
        private readonly RecordsSecurityEvents $security,
    ) {}

    /**
     * Scans, stores and stages one file. The same file and date again returns the batch already staged or applied, unless that one was
     * abandoned; another date is refused.
     *
     * @return array{batch: \stdClass, created: bool}
     */
    public function start(User $admin, string $contents, string $publicationDate): array
    {
        if (strlen($contents) > (int) config('hmo.import.max_kilobytes') * 1024) {
            throw HmoRefused::field('file', 'file_too_large', 'The file is too large.');
        }
        try {
            $result = $this->scanner->scan($contents);
        } catch (ScannerUnavailable $e) {
            report($e);
            throw new HmoRefused('scanner_unavailable', 'The file could not be checked for malware. Try again.', ErrorCode::DependencyUnavailable);
        }
        if ($result->infected) {
            $this->security->record(SecurityEventType::MalwareDetected, $admin->id, ['context' => 'hmo_import']);
            throw HmoRefused::field('file', 'malware_detected', 'The file failed the malware scan.');
        }
        $rows = $this->csv->parse($contents);
        $sha = hash('sha256', $contents);

        return $this->locked(function () use ($admin, $contents, $publicationDate, $rows, $sha) {
            $sourceId = $this->sourceId();
            $existing = DB::table('hmo_import_batches')->where('hmo_data_source_id', $sourceId)->where('raw_file_sha256', $sha)->where('status', '<>', 'ABANDONED')->first(['id', 'source_publication_date']);
            if ($existing !== null) {
                if ((string) $existing->source_publication_date !== $publicationDate) {
                    throw new HmoRefused('import_date_differs', 'This file was already uploaded with the publication date '.$existing->source_publication_date.'.');
                }

                return ['batch' => $this->find((string) $existing->id), 'created' => false];
            }

            $records = $this->diff->compare($rows, $this->listed($sourceId));

            $id = (string) Str::uuid7();
            $path = "hmo-imports/{$id}.bin";
            $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'removed' => 0, 'invalid' => 0];
            foreach ($records as $r) {
                $counts[strtolower($r['diff_type'])]++;
                $counts['invalid'] += $this->blocked($r['errors']) ? 1 : 0;
            }

            DB::table('hmo_import_batches')->insert([
                'id' => $id, 'hmo_data_source_id' => $sourceId, 'retrieved_at' => now(), 'source_publication_date' => $publicationDate, 'raw_file_path' => $path,
                'raw_file_sha256' => $sha, 'parser_version' => (string) config('hmo.import.parser_version'), 'status' => 'IN_REVIEW', 'counts' => json_encode($counts),
                'started_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($records as $r) {
                DB::table('hmo_import_records')->insert([
                    'id' => (string) Str::uuid7(), 'hmo_import_batch_id' => $id, 'row_number' => $r['row_number'], 'raw_data' => $r['raw'] === null ? null : json_encode($r['raw']),
                    'parsed_name' => $r['name'], 'parsed_legal_name' => $r['legal_name'], 'parsed_license_number' => $r['license'], 'normalized_name' => $r['normalized'],
                    'match_key' => $r['key'], 'validation_errors' => $r['errors'] === [] ? null : json_encode($r['errors']), 'diff_type' => $r['diff_type'],
                    'matched_hmo_id' => $r['matched_hmo_id'], 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            Storage::disk((string) config('mediconnect.credentials.disk'))->put($path, Crypt::encryptString($contents));
            $this->audit->record('hmo.import_staged', 'hmo_import_batch', $id, ['started_by' => $admin->id, 'sha256' => $sha, 'counts' => $counts]);

            return ['batch' => $this->find($id), 'created' => true];
        });
    }

    /** @return LengthAwarePaginator<int, \stdClass> newest first */
    public function list(int $perPage, int $page): LengthAwarePaginator
    {
        $total = DB::table('hmo_import_batches')->count();
        $items = $this->batches()->orderByDesc('b.created_at')->orderByDesc('b.id')->forPage($page, $perPage)->get()->all();

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    public function find(string $id): \stdClass
    {
        return $this->batches()->where('b.id', $id)->first() ?? throw HmoRefused::notFound('The import');
    }

    /**
     * The staged rows with what the directory holds now, file order first, then removals.
     *
     * @param  array{diff_type?: string|null, review_decision?: string|null}  $filters
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function records(string $batchId, array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $this->find($batchId);
        $query = $this->recordQuery()->where('r.hmo_import_batch_id', $batchId);
        foreach (['diff_type', 'review_decision'] as $field) {
            if (($filters[$field] ?? null) !== null) {
                $query->where("r.{$field}", $filters[$field]);
            }
        }
        $total = (clone $query)->count();
        $items = $query->orderByRaw('r.row_number NULLS LAST')->orderBy('r.id')->forPage($page, $perPage)->get()->all();

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /** `$version` is the `current.version` the reviewer saw; an approval of a row that names an organization needs it. */
    public function decide(User $admin, string $batchId, string $recordId, string $decision, ?string $version = null): \stdClass
    {
        return $this->locked(function () use ($admin, $batchId, $recordId, $decision, $version) {
            $this->open($batchId);
            $record = DB::table('hmo_import_records')->where('id', $recordId)->where('hmo_import_batch_id', $batchId)->first()
                ?? throw HmoRefused::notFound('The import row');
            if (! in_array($record->diff_type, self::ACTIONABLE, true)) {
                throw new HmoRefused('nothing_to_decide', 'This row changes nothing.');
            }
            if ($decision === 'APPROVE' && $this->blocked($this->errors($record))) {
                throw new HmoRefused('record_invalid', 'This row has errors and cannot be approved. Reject or defer it, or upload a corrected file.');
            }
            $seen = null;
            if ($decision === 'APPROVE' && $record->matched_hmo_id !== null) {
                if ($version === null) {
                    throw HmoRefused::field('organization_version', 'version_required', 'Send the version of the organization you reviewed.');
                }
                if ($version !== DB::table('hmos as h')->where('h.id', $record->matched_hmo_id)->selectRaw(self::VERSION.' as version')->value('version')) {
                    throw new HmoRefused('organization_changed', 'The organization changed after you loaded this row. Load it again and decide.');
                }
                $seen = $version;
            }
            DB::table('hmo_import_records')->where('id', $recordId)->update(['review_decision' => $decision, 'reviewed_version' => $seen, 'reviewed_by' => $admin->id, 'reviewed_at' => now(), 'updated_at' => now()]);
            $this->audit->record('hmo.import_row_decided', 'hmo_import_batch', $batchId, ['record_id' => $recordId, 'hmo_id' => $record->matched_hmo_id, 'previous_decision' => $record->review_decision, 'decision' => $decision]);

            return $this->recordQuery()->where('r.id', $recordId)->first() ?? throw HmoRefused::notFound('The import row');
        });
    }

    /** Writes the approved rows, all or nothing. Refused while a change is undecided or deferred (an applied file cannot be reopened), or
     * when the whole file no longer compares as it did when it was staged. */
    public function apply(User $admin, string $batchId): \stdClass
    {
        return $this->locked(function () use ($admin, $batchId) {
            $batch = $this->open($batchId);
            $newer = DB::table('hmo_import_batches')->where('hmo_data_source_id', $batch->hmo_data_source_id)->where('status', 'APPLIED')
                ->where('source_publication_date', '>', $batch->source_publication_date)->exists();
            if ($newer) {
                throw new HmoRefused('import_outdated', 'A newer publication of this register was already applied.');
            }
            $records = DB::table('hmo_import_records')->where('hmo_import_batch_id', $batchId)->orderByRaw('row_number NULLS LAST')->orderBy('id')->get();
            if ($records->contains(fn ($r) => in_array($r->diff_type, self::ACTIONABLE, true) && in_array($r->review_decision, ['PENDING', 'DEFER'], true))) {
                throw new HmoRefused('review_incomplete', 'Approve or reject every new, changed and removed row first.');
            }
            $approved = $records->where('review_decision', 'APPROVE');
            $this->assertStillCurrent($batch, $records->all());

            $reference = config('hmo.import.source.name').' ('.config('hmo.import.source.url').'), published '.$batch->source_publication_date.', import '.$batchId;
            foreach ($records as $r) {
                $appliedId = match (true) {
                    $r->diff_type === 'UNCHANGED' => $this->blocked($this->errors($r)) ? null : (string) $r->matched_hmo_id,
                    $r->review_decision !== 'APPROVE' => null,
                    default => $this->write($admin, $r, $reference, (string) $batch->source_publication_date),
                };
                if ($appliedId !== null) {
                    DB::table('hmo_import_records')->where('id', $r->id)->update(['applied_hmo_id' => $appliedId, 'updated_at' => now()]);
                }
            }
            DB::table('hmo_import_batches')->where('id', $batchId)->update(['status' => 'APPLIED', 'applied_by' => $admin->id, 'applied_at' => now(), 'updated_at' => now()]);
            $this->audit->record('hmo.import_applied', 'hmo_import_batch', $batchId, [
                'approved' => $approved->count(), 'rejected' => $records->where('review_decision', 'REJECT')->count(),
                'publication_date' => (string) $batch->source_publication_date, 'sha256' => (string) $batch->raw_file_sha256,
            ]);

            return $this->find($batchId);
        });
    }

    public function abandon(User $admin, string $batchId): \stdClass
    {
        return $this->locked(function () use ($admin, $batchId) {
            $this->open($batchId);
            DB::table('hmo_import_batches')->where('id', $batchId)->update(['status' => 'ABANDONED', 'updated_at' => now()]);
            $this->audit->record('hmo.import_abandoned', 'hmo_import_batch', $batchId, ['abandoned_by' => $admin->id]);

            return $this->find($batchId);
        });
    }

    private function write(User $admin, \stdClass $r, string $reference, string $date): string
    {
        $source = ['source_reference' => $reference, 'source_date' => $date];
        if ($r->diff_type === 'NEW') {
            return $this->directory->create($admin, [
                'canonical_name' => (string) $r->parsed_name, 'legal_name' => $r->parsed_legal_name, 'organization_type' => 'HMO',
                'regulatory_status' => 'WITH_CERTIFICATE_OF_AUTHORITY', 'ic_license_number' => $r->parsed_license_number, ...$source,
            ], true)->id;
        }
        $change = $r->diff_type === 'REMOVED'
            ? ['regulatory_status' => 'NOT_LISTED']
            : [
                'legal_name' => $r->parsed_legal_name, 'regulatory_status' => 'WITH_CERTIFICATE_OF_AUTHORITY', 'verification_status' => 'VERIFIED',
                ...($r->parsed_license_number === null ? [] : ['ic_license_number' => $r->parsed_license_number]), ...$source,
            ];

        return $this->directory->update($admin, (string) $r->matched_hmo_id, $change)->id;
    }

    /**
     * Organizations an applied import of this source listed: every file line that matched or created one, whatever was decided.
     *
     * @return list<string>
     */
    private function listed(string $sourceId): array
    {
        return array_values(DB::table('hmo_import_records as r')->join('hmo_import_batches as b', 'b.id', '=', 'r.hmo_import_batch_id')
            ->where('b.hmo_data_source_id', $sourceId)->where('b.status', 'APPLIED')->whereNotNull('r.row_number')
            ->pluck(DB::raw('coalesce(r.applied_hmo_id, r.matched_hmo_id) as hmo_id'))->filter()->map(fn ($id) => (string) $id)->all());
    }

    /**
     * Locks the matched organizations (id order, as a merge does), compares the whole file again and refuses when any row, its errors or
     * the set of removals differs from what was staged, or an approved organization is not the version the reviewer saw.
     *
     * @param  array<int, \stdClass>  $records  in file order, removals last
     */
    private function assertStillCurrent(\stdClass $batch, array $records): void
    {
        $ids = array_values(array_filter(array_map(fn (\stdClass $r) => $r->matched_hmo_id, $records)));
        DB::table('hmos')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        $versions = DB::table('hmos as h')->whereIn('h.id', $ids)->pluck(DB::raw(self::VERSION.' as version'), 'h.id');

        $file = array_values(array_filter($records, fn (\stdClass $r) => $r->row_number !== null));
        $again = $this->diff->compare(array_map(fn (\stdClass $r) => $this->row($r), $file), $this->listed((string) $batch->hmo_data_source_id));

        $then = $now = $labels = [];
        foreach ($records as $r) {
            $key = $r->row_number ?? 'removed:'.$r->matched_hmo_id;
            $labels[$key] = $r->row_number ?? $r->parsed_name;
            $then[$key] = [$r->diff_type, $r->matched_hmo_id, $this->errors($r)];
        }
        foreach ($again as $r) {
            $key = $r['row_number'] ?? 'removed:'.$r['matched_hmo_id'];
            $labels[$key] ??= $r['row_number'] ?? $r['name'];
            $now[$key] = [$r['diff_type'], $r['matched_hmo_id'], $r['errors']];
        }

        $stale = [];
        foreach ($labels as $key => $label) {
            if (($then[$key] ?? null) !== ($now[$key] ?? null)) {
                $stale[$key] = $label;
            }
        }
        foreach ($records as $r) {
            if ($r->review_decision === 'APPROVE' && $r->matched_hmo_id !== null && $r->reviewed_version !== $versions->get($r->matched_hmo_id)) {
                $key = $r->row_number ?? 'removed:'.$r->matched_hmo_id;
                $stale[$key] = $labels[$key];
            }
        }
        if ($stale !== []) {
            throw new HmoRefused('import_stale', 'The directory changed after review (rows: '.implode(', ', array_slice($stale, 0, 10)).'). Abandon this import and upload the file again.');
        }
    }

    /** @return array{legal_name: string, trade_name: string, license_number: string} */
    private function row(\stdClass $record): array
    {
        /** @var array{legal_name: string, trade_name: string, license_number: string} $row */
        $row = json_decode((string) $record->raw_data, true);

        return $row;
    }

    /** @return list<string> */
    private function errors(\stdClass $record): array
    {
        /** @var list<string> $errors */
        $errors = json_decode((string) ($record->validation_errors ?? '[]'), true);

        return $errors;
    }

    /**
     * `matched_through_merge` is a note; every other code blocks approval.
     *
     * @param  list<string>  $errors
     */
    private function blocked(array $errors): bool
    {
        return array_diff($errors, ['matched_through_merge']) !== [];
    }

    private function open(string $batchId): \stdClass
    {
        $batch = DB::table('hmo_import_batches')->where('id', $batchId)->lockForUpdate()->first() ?? throw HmoRefused::notFound('The import');
        if ($batch->status !== 'IN_REVIEW') {
            throw new HmoRefused('import_closed', 'This import was already applied or abandoned.');
        }

        return $batch;
    }

    private function sourceId(): string
    {
        $name = (string) config('hmo.import.source.name');
        $id = DB::table('hmo_data_sources')->where('name', $name)->where('source_type', 'REGULATOR_REGISTER')->value('id');
        if ($id !== null) {
            return (string) $id;
        }
        $id = (string) Str::uuid7();
        DB::table('hmo_data_sources')->insert([
            'id' => $id, 'name' => $name, 'source_type' => 'REGULATOR_REGISTER', 'url' => config('hmo.import.source.url'),
            'is_authoritative' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function batches(): Builder
    {
        return DB::table('hmo_import_batches as b')->join('hmo_data_sources as s', 's.id', '=', 'b.hmo_data_source_id')
            ->select(['b.*', 's.name as source_name', 's.source_type', 's.url as source_url']);
    }

    private function recordQuery(): Builder
    {
        return DB::table('hmo_import_records as r')->leftJoin('hmos as h', 'h.id', '=', 'r.matched_hmo_id')->select([
            'r.*', 'h.canonical_name as current_name', 'h.legal_name as current_legal_name', 'h.ic_license_number as current_license_number',
            'h.regulatory_status as current_regulatory_status', 'h.verification_status as current_verification_status', 'h.status as current_status',
        ])->selectRaw(self::VERSION.' as current_version');
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        return HmoTransaction::run(function () use ($work) {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('hmo-import', 0))");

            return $work();
        });
    }
}
