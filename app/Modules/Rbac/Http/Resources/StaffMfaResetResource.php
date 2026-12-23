<?php

namespace App\Modules\Rbac\Http\Resources;

use App\Modules\Rbac\Models\RoleGrantRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a staff two-step reset did. Never a code or a secret. */
final class StaffMfaResetResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var RoleGrantRequest|null $pending */
        $pending = $this->resource;

        return [
            /** @var 'RESET'|'PENDING_SECOND_APPROVAL' */
            'status' => $pending === null ? 'RESET' : 'PENDING_SECOND_APPROVAL',
            /** The request a second SUPER_ADMIN approves at /admin/role-grant-requests; null when the reset is done. */
            'request_id' => $pending?->id,
        ];
    }
}
