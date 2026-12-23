<?php

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Contracts\ReadsAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class AuditReader implements ReadsAudit
{
    public function lastAt(string $action, string $subjectType, string $subjectId, ?string $role = null): ?CarbonImmutable
    {
        $at = DB::table('audit_logs')->where('subject_type', $subjectType)->where('subject_id', $subjectId)->where('action', $action)
            ->when($role !== null, fn ($q) => $q->where('changes->role', $role))->max('occurred_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at)->utc();
    }
}
