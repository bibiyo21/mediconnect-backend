<?php

namespace App\Modules\Rbac\Http\Resources;

use App\Modules\Rbac\Models\RoleGrantRequest;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A role grant request as a SUPER_ADMIN sees it. The `can_*` flags say what the caller may do now; the decision is checked again under lock.
 *
 * @mixin RoleGrantRequest
 */
final class RoleGrantRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var RoleGrantRequest $r */
        $r = $this->resource;
        $viewer = $request->user();
        $viewerId = $viewer instanceof User ? $viewer->id : null;
        $status = $r->effectiveStatus();
        $open = $status === 'PENDING';

        return [
            'id' => $r->id,
            /** @var 'FINANCE_OFFICER'|'SUPER_ADMIN' */
            'role' => $r->role,
            /**
             * GRANT gives the role on approval; REVOKE removes it (SUPER_ADMIN only); MFA_RESET resets the two-step sign-in of an account
             * holding the role (made by POST /admin/users/{id}/mfa-reset).
             *
             * @var 'GRANT'|'REVOKE'|'MFA_RESET'
             */
            'action' => $r->action,
            /** @var 'PENDING'|'APPROVED'|'REJECTED'|'CANCELLED'|'EXPIRED' */
            'status' => $status,
            /** The account whose role changes if the request is approved. */
            'target' => ['id' => $r->target_user_id, 'email' => (string) $r->getAttribute('target_email')],
            /**
             * When the two-step sign-in of this account was last reset; null when never. Ask why before approving a role after a recent reset.
             *
             * @var string|null
             */
            'target_mfa_reset_at' => $r->getAttribute('target_mfa_reset_at'),
            /** The person who made the request. */
            'requested_by' => ['id' => $r->requested_by, 'email' => (string) $r->getAttribute('requester_email')],
            'request_reason' => $r->request_reason,
            'expires_at' => $r->expires_at->toIso8601ZuluString(),
            'decided_by' => $r->decided_by,
            'decided_at' => $r->decided_at?->toIso8601ZuluString(),
            'decision_reason' => $r->decision_reason,
            'created_at' => $r->created_at->toIso8601ZuluString(),
            /** True when you are a different SUPER_ADMIN from the requester and the grantee and the request is still open. */
            'can_approve' => $open && $viewerId !== null && $viewerId !== $r->requested_by && $viewerId !== $r->target_user_id,
            /** True when you are not the requester and the request is still open. */
            'can_reject' => $open && $viewerId !== null && $viewerId !== $r->requested_by,
            /** True when you made the request and it is still open. */
            'can_cancel' => $open && $viewerId !== null && $viewerId === $r->requested_by,
        ];
    }
}
