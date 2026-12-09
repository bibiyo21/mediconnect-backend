<?php

namespace App\Modules\Rbac\Services;

use App\Modules\Rbac\Exceptions\RoleGrantRefused;
use App\Modules\Rbac\Models\RoleGrantRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads role grant requests for SUPER_ADMINs, newest first, with the emails of the grantee and the requester. A pending request whose time is
 * up counts as EXPIRED here, before the sweep has written it, so the list never offers a decision that would be refused.
 */
final class RoleGrantReader
{
    /** @return LengthAwarePaginator<int, RoleGrantRequest> */
    public function list(?string $status, int $perPage): LengthAwarePaginator
    {
        return $this->query()
            ->when($status === 'PENDING', fn (Builder $q) => $q->where('role_grant_requests.status', 'PENDING')->where('role_grant_requests.expires_at', '>', now()))
            ->when($status === 'EXPIRED', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('role_grant_requests.status', 'EXPIRED')
                ->orWhere(fn (Builder $p) => $p->where('role_grant_requests.status', 'PENDING')->where('role_grant_requests.expires_at', '<=', now()))))
            ->when($status !== null && ! in_array($status, ['PENDING', 'EXPIRED'], true), fn (Builder $q) => $q->where('role_grant_requests.status', $status))
            ->orderByDesc('role_grant_requests.created_at')->orderByDesc('role_grant_requests.id')
            ->paginate($perPage);
    }

    public function find(string $id): RoleGrantRequest
    {
        return $this->query()->where('role_grant_requests.id', $id)->first() ?? throw RoleGrantRefused::notFound();
    }

    /** @return Builder<RoleGrantRequest> */
    private function query(): Builder
    {
        return RoleGrantRequest::query()
            ->join('users as target', 'target.id', '=', 'role_grant_requests.target_user_id')
            ->join('users as requester', 'requester.id', '=', 'role_grant_requests.requested_by')
            ->select('role_grant_requests.*', 'target.email as target_email', 'requester.email as requester_email');
    }
}
