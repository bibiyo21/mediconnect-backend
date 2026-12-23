<?php

namespace App\Modules\Audit\Contracts;

use Carbon\CarbonImmutable;

/** When something last happened to a record, read from audit_logs. */
interface ReadsAudit
{
    /** @param string|null $role only rows whose changes name this role */
    public function lastAt(string $action, string $subjectType, string $subjectId, ?string $role = null): ?CarbonImmutable;
}
