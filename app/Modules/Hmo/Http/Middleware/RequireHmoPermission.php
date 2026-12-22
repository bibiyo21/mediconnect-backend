<?php

namespace App\Modules\Hmo\Http\Middleware;

use App\Modules\Audit\Contracts\RecordsAudit;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * `hmo.permission:hmos.merge` — the same check as `can:`, and a refusal is also written to the audit log (who tried which permission on which
 * route; never the body). Directory changes are sensitive (§20.3, §26.2), so an attempt without the grant is itself a record to review.
 * Put the throttle before it so a flood of refused calls cannot flood the audit log.
 */
final class RequireHmoPermission
{
    public function __construct(private readonly RecordsAudit $audit) {}

    public function handle(Request $request, Closure $next, string $permission): mixed
    {
        $user = $request->user();
        if ($user === null || ! $user->can($permission)) {
            $this->audit->record('hmo.permission_denied', null, null, ['permission' => $permission, 'method' => $request->method(), 'route' => (string) $request->route()?->uri()]);

            throw new AuthorizationException;
        }

        return $next($request);
    }
}
