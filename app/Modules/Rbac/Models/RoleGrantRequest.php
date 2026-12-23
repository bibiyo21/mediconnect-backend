<?php

namespace App\Modules\Rbac\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A request to grant a sensitive role, waiting for a second SUPER_ADMIN (HAG-87). Rows are written by RoleGrantRequests only; nothing here
 * grants a role by itself.
 *
 * @property string $id
 * @property string $target_user_id
 * @property string $role
 * @property string $action GRANT, REVOKE or MFA_RESET
 * @property string $status PENDING, APPROVED, REJECTED, CANCELLED or EXPIRED (stored; see effectiveStatus())
 * @property string $requested_by
 * @property string $request_reason
 * @property CarbonImmutable $expires_at
 * @property string|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_reason
 * @property CarbonImmutable $created_at
 */
class RoleGrantRequest extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** A request nobody decided in time is EXPIRED to the reader before the sweep has written it. */
    public function effectiveStatus(): string
    {
        return $this->status === 'PENDING' && ! $this->expires_at->isFuture() ? 'EXPIRED' : $this->status;
    }
}
