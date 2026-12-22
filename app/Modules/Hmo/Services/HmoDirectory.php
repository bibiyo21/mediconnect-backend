<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\Events\HmoDirectoryChanged;
use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Modules\Hmo\Models\Hmo;
use App\Modules\Users\Models\User;
use App\Shared\Exceptions\InvalidValue;
use App\Shared\Services\Outbox;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Canonical HMO organizations as administrators manage them (§12.1, §12.5, §13.5). Nothing here is automatic: an organization is VERIFIED
 * only when an administrator says so with a source reference, a name that matches another organization is a duplicate candidate for
 * review and never a merge, and an alias is verified only by `hmos.manage_aliases`. A merged organization is read-only.
 */
final class HmoDirectory
{
    public function __construct(
        private readonly HmoNameNormalizer $normalizer,
        private readonly HmoDuplicates $duplicates,
        private readonly RecordsAudit $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array{status?: string|null, verification_status?: string|null, q?: string|null}  $filters
     * @return LengthAwarePaginator<int, Hmo>
     */
    public function list(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = Hmo::query()->orderBy('canonical_name')->orderBy('id');
        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }
        if (($filters['verification_status'] ?? null) !== null) {
            $query->where('verification_status', $filters['verification_status']);
        }
        if (($filters['q'] ?? null) !== null) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower((string) $filters['q'])).'%';
            $query->whereRaw('(lower(canonical_name) LIKE ? OR lower(legal_name) LIKE ?)', [$like, $like]);
        }

        return $query->paginate($perPage);
    }

    public function find(string $id): Hmo
    {
        return Hmo::query()->find($id) ?? throw HmoRefused::notFound('The organization');
    }

    /**
     * Creates an organization. `verify` makes it VERIFIED at once, which needs a source reference (never invented, §12.2).
     *
     * @param  array{canonical_name: string, legal_name?: string|null, organization_type: string, regulatory_status: string, ic_license_number?: string|null, source_reference?: string|null, source_date?: string|null}  $data
     */
    public function create(User $admin, array $data, bool $verify): Hmo
    {
        $legal = trim((string) ($data['legal_name'] ?? '')) ?: trim($data['canonical_name']);
        $name = $this->normalize($data['canonical_name']);
        $source = trim((string) ($data['source_reference'] ?? ''));
        if ($verify && $source === '') {
            throw HmoRefused::field('source_reference', 'source_required', 'A source reference is required to verify an organization.');
        }

        return HmoTransaction::run(function () use ($admin, $data, $verify, $legal, $name, $source) {
            $hmo = new Hmo;
            $id = (string) Str::uuid7();
            $hmo->forceFill([
                'canonical_name' => trim($data['canonical_name']), 'legal_name' => $legal, 'slug' => $this->slug($data['canonical_name'], $id),
                'normalized_name' => $name['normalized'], 'match_key' => $name['key'], 'organization_type' => $data['organization_type'],
                'regulatory_status' => $data['regulatory_status'], 'ic_license_number' => $data['ic_license_number'] ?? null,
                'source_reference' => $source === '' ? null : $source, 'source_date' => $data['source_date'] ?? null,
                'verification_status' => $verify ? 'VERIFIED' : 'UNVERIFIED', 'verified_at' => $verify ? now() : null, 'verified_by' => $verify ? $admin->id : null,
                'created_by' => $admin->id,
            ]);
            $hmo->id = $id;
            $hmo->save();

            $this->audit->record('hmo.created', 'hmo', $id, ['verification_status' => $hmo->verification_status, 'organization_type' => $data['organization_type']]);
            $this->duplicates->scan($id);
            $this->outbox->record(new HmoDirectoryChanged($id));

            return $hmo->refresh();
        });
    }

    /**
     * Changes an organization (administrator edit, verify, reject, deactivate). Row-locked; a MERGED row is refused. Names are normalized again.
     *
     * @param  array<string, mixed>  $data  any of canonical_name, legal_name, organization_type, regulatory_status, ic_license_number, source_reference, source_date, verification_status, status
     */
    public function update(User $admin, string $id, array $data): Hmo
    {
        return HmoTransaction::run(function () use ($admin, $id, $data) {
            /** @var Hmo|null $hmo */
            $hmo = Hmo::query()->whereKey($id)->lockForUpdate()->first();
            if ($hmo === null) {
                throw HmoRefused::notFound('The organization');
            }
            if ($hmo->status === 'MERGED') {
                throw new HmoRefused('hmo_merged', 'This organization was merged into another and cannot be changed.');
            }

            $audited = ['canonical_name', 'legal_name', 'ic_license_number', 'source_reference', 'verification_status', 'status', 'regulatory_status'];
            $before = $hmo->only($audited);
            $renamed = false;
            foreach (['legal_name', 'organization_type', 'regulatory_status', 'ic_license_number', 'source_reference', 'source_date'] as $field) {
                if (array_key_exists($field, $data)) {
                    $hmo->setAttribute($field, is_string($data[$field]) && trim($data[$field]) === '' ? null : $data[$field]);
                }
            }
            // Cleared: the common name stands in, as on create (the column is never empty).
            if (trim((string) $hmo->legal_name) === '') {
                $hmo->legal_name = trim((string) ($data['canonical_name'] ?? $hmo->canonical_name));
            }
            if (isset($data['canonical_name']) && trim((string) $data['canonical_name']) !== $hmo->canonical_name) {
                $name = $this->normalize((string) $data['canonical_name']);
                $hmo->forceFill(['canonical_name' => trim((string) $data['canonical_name']), 'normalized_name' => $name['normalized'], 'match_key' => $name['key']]);
                $renamed = true;
            }
            if (isset($data['status'])) {
                $hmo->status = $data['status'];
                $hmo->is_active = $data['status'] === 'ACTIVE';
            }
            if (isset($data['verification_status']) && $data['verification_status'] !== $hmo->verification_status) {
                $this->applyVerification($hmo, (string) $data['verification_status'], $admin);
            } elseif ($hmo->verification_status === 'VERIFIED' && trim((string) $hmo->source_reference) === '') {
                throw HmoRefused::field('source_reference', 'source_required', 'A verified organization keeps its source reference.');
            }

            $hmo->updated_by = $admin->id;
            $hmo->save();
            $this->audit->record('hmo.updated', 'hmo', $id, ['before' => $before, 'after' => $hmo->only($audited)]);
            if ($renamed) {
                $this->duplicates->scan($id);
            }
            $this->outbox->record(new HmoDirectoryChanged($id));

            return $hmo->refresh();
        });
    }

    /**
     * Adds a verified alias. Refused with 409 when another organization already holds that alias or is named that.
     *
     * @param  array{alias_name: string, alias_type: string, source_reference?: string|null}  $data
     */
    public function addAlias(User $admin, string $hmoId, array $data): string
    {
        $normalized = $this->normalize($data['alias_name'], 'alias_name')['normalized'];

        return HmoTransaction::run(function () use ($hmoId, $data, $normalized) {
            /** @var Hmo|null $hmo */
            $hmo = Hmo::query()->whereKey($hmoId)->lockForUpdate()->first();
            if ($hmo === null) {
                throw HmoRefused::notFound('The organization');
            }
            if ($hmo->status === 'MERGED') {
                throw new HmoRefused('hmo_merged', 'This organization was merged into another. Add the alias to the organization it became.');
            }
            if ($this->namesAnother($data['alias_name'], $normalized, [$hmoId])) {
                throw new HmoRefused('alias_names_another_hmo', 'Another organization already has this name.');
            }

            $id = (string) Str::uuid7();
            try {
                DB::transaction(fn () => DB::table('hmo_aliases')->insert([
                    'id' => $id, 'hmo_id' => $hmoId, 'alias_name' => trim($data['alias_name']), 'normalized_alias' => $normalized, 'alias_type' => $data['alias_type'],
                    'verification_status' => 'VERIFIED', 'source_reference' => $data['source_reference'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]));
            } catch (QueryException $e) {
                if ($e->getCode() === '23505') {
                    throw new HmoRefused('alias_conflict', 'This alias already belongs to a verified organization.');
                }
                throw $e;
            }
            $this->audit->record('hmo.alias_added', 'hmo', $hmoId, ['alias_id' => $id, 'alias_type' => $data['alias_type']]);
            $this->duplicates->scan($hmoId);
            $this->outbox->record(new HmoDirectoryChanged($hmoId));

            return $id;
        });
    }

    /**
     * Whether a non-merged organization outside `$except` is named this: such a name must not become a verified alias, which would win over it.
     *
     * @param  list<string>  $except
     */
    public function namesAnother(string $name, string $normalized, array $except): bool
    {
        return DB::table('hmos')->whereNotIn('id', $except)->where('status', '<>', 'MERGED')
            ->where(fn ($q) => $q->where('normalized_name', $normalized)->orWhereRaw('lower(btrim(canonical_name)) = ?', [mb_strtolower(trim($name))]))->exists();
    }

    private function applyVerification(Hmo $hmo, string $to, User $admin): void
    {
        if ($to === 'VERIFIED') {
            if (trim((string) $hmo->source_reference) === '') {
                throw HmoRefused::field('source_reference', 'source_required', 'A source reference is required to verify an organization.');
            }
            $hmo->forceFill(['verification_status' => 'VERIFIED', 'verified_at' => now(), 'verified_by' => $admin->id]);

            return;
        }
        $hmo->forceFill(['verification_status' => $to, 'verified_at' => null, 'verified_by' => null]);
    }

    /** @return array{normalized: string, key: string} */
    private function normalize(string $name, string $field = 'canonical_name'): array
    {
        try {
            $n = $this->normalizer->normalize($name);
        } catch (InvalidValue) {
            throw HmoRefused::field($field, 'invalid_name', 'The name must contain letters or digits and not be too long.');
        }

        return ['normalized' => $n->normalizedName, 'key' => $n->matchKey];
    }

    private function slug(string $name, string $id): string
    {
        $base = Str::slug(mb_substr($name, 0, 80)) ?: 'hmo';

        return DB::table('hmos')->where('slug', $base)->exists() ? $base.'-'.substr($id, -8) : $base;
    }
}
