<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Hmo\Models\Hmo;
use App\Modules\Hmo\Models\HmoAlias;
use Illuminate\Database\Eloquent\Builder;

/**
 * The public HMO directory as search sees it: only active, VERIFIED organizations and their VERIFIED aliases (D-29). Names only:
 * never submissions, memberships, licence numbers or anything about a person.
 */
final class HmoDocuments
{
    /** @return Builder<Hmo> the only organizations that may appear in public search */
    public function listed(): Builder
    {
        return Hmo::query()->where('status', 'ACTIVE')->where('is_active', true)->where('verification_status', 'VERIFIED');
    }

    /** @return list<array<string, mixed>> one document, or none when the organization is not public */
    public function forHmo(string $id): array
    {
        $hmo = $this->listed()->whereKey($id)->first();
        if ($hmo === null) {
            return [];
        }

        return [[
            'id' => $hmo->id,
            'hmo_id' => $hmo->id,
            'name' => (string) $hmo->getAttribute('canonical_name'),
            'legal_name' => (string) $hmo->getAttribute('legal_name'),
            'aliases' => HmoAlias::query()->where('hmo_id', $hmo->id)->where('verification_status', 'VERIFIED')->orderBy('alias_name')->pluck('alias_name')->all(),
            'updated_at' => now()->getTimestamp(),
        ]];
    }
}
