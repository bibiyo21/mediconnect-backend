<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Contracts\OrganizationLocks;
use App\Modules\Hmo\Exceptions\HmoRefused;
use Closure;
use Illuminate\Support\Facades\DB;

final class HmoOrganizationLocks implements OrganizationLocks
{
    public function transaction(Closure $work): mixed
    {
        return HmoTransaction::run($work);
    }

    public function lockForUse(string $hmoId, bool $requireListed = true, bool $allowMerged = false): \stdClass
    {
        $row = DB::table('hmos')->where('id', $hmoId)->sharedLock()->first();
        if ($row === null) {
            throw HmoRefused::notFound('The organization');
        }
        if ($row->status === 'MERGED' && ! $allowMerged) {
            throw new HmoRefused('hmo_merged', 'This organization was merged into another. Choose the organization it became.');
        }
        if ($requireListed && ($row->status !== 'ACTIVE' || ! $row->is_active || $row->verification_status !== 'VERIFIED')) {
            throw HmoRefused::field('hmo_id', 'hmo_not_verified', 'Choose an active, verified organization.');
        }

        return $row;
    }
}
