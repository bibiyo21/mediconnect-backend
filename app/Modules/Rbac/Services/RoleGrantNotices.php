<?php

namespace App\Modules\Rbac\Services;

use App\Modules\Notifications\Contracts\SendsNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the other SUPER_ADMINs that a role change waits for them; on approval tells the grantee and every active SUPER_ADMIN (HAG-87, M-1). The text is the
 * same generic sentence for the in-app notice and the push, with no role name, no name and no reason: a lock screen shows it (§18.3). Each
 * notice is stored in the caller's transaction inside its own savepoint, so a failure to store one is logged without personal data and
 * neither blocks nor undoes the decision. The pushes are queued after commit by the notification service.
 */
final class RoleGrantNotices
{
    public const REQUESTED_TITLE = 'Approval needed';

    public const REQUESTED_BODY = 'A privileged access request is waiting for a second SUPER_ADMIN. Open MediConnect to review it.';

    public const APPROVED_TITLE = 'Your access was updated';

    public const APPROVED_BODY = 'Your account access was updated. Open MediConnect to review it. Contact support if you did not expect this.';

    public const ADMIN_APPROVED_TITLE = 'Privileged access changed';

    public const ADMIN_APPROVED_BODY = 'A privileged access request was approved. Open MediConnect to review it. Tell the other SUPER_ADMINs if you did not expect this.';

    public const RESET_TITLE = 'Sign-in security reset';

    public const RESET_BODY = 'Two-step verification on your account was reset. Set it up again when you sign in. Contact your administrator if you did not expect this.';

    public const ADMIN_RESET_BODY = 'A two-step verification reset was carried out. Open MediConnect to review it. Tell the other SUPER_ADMINs if you did not expect this.';

    public const RESET_REQUESTED_BODY = 'A reset of your two-step verification was requested. Contact your administrator now if you did not ask for it.';

    public function __construct(private readonly SendsNotifications $notifications) {}

    /** @param list<string> $userIds every other active SUPER_ADMIN */
    public function requested(array $userIds, string $requestId): void
    {
        foreach ($userIds as $userId) {
            $this->send($userId, 'rbac.role_grant_requested', self::REQUESTED_TITLE, self::REQUESTED_BODY, $requestId);
        }
    }

    public function approved(string $granteeId, string $requestId): void
    {
        $this->send($granteeId, 'rbac.role_grant_approved', self::APPROVED_TITLE, self::APPROVED_BODY, $requestId);
    }

    /** @param list<string> $userIds every active SUPER_ADMIN except the grantee (sec-financegrant M-1); no request id for a shell bootstrap */
    public function approvedToAdmins(array $userIds, ?string $requestId): void
    {
        foreach ($userIds as $userId) {
            $this->send($userId, 'rbac.role_grant_approved_admin', self::ADMIN_APPROVED_TITLE, self::ADMIN_APPROVED_BODY, $requestId);
        }
    }

    public function mfaResetRequested(string $userId): void
    {
        $this->send($userId, 'rbac.mfa_reset_requested', self::RESET_TITLE, self::RESET_REQUESTED_BODY, null);
    }

    /** @param list<string> $adminIds every active SUPER_ADMIN except the person */
    public function mfaReset(string $userId, array $adminIds): void
    {
        $this->send($userId, 'rbac.mfa_reset', self::RESET_TITLE, self::RESET_BODY, null);
        foreach ($adminIds as $adminId) {
            $this->send($adminId, 'rbac.mfa_reset_admin', self::RESET_TITLE, self::ADMIN_RESET_BODY, null);
        }
    }

    private function send(string $userId, string $type, string $title, string $body, ?string $requestId): void
    {
        try {
            // A savepoint inside the caller's transaction: the notice commits with the decision, or, if it fails, only the notice is dropped.
            DB::transaction(fn () => $this->notifications->notify($userId, $type, $title, $body, array_filter(['role_grant_request_id' => $requestId, 'push_title' => $title, 'push_body' => $body], fn (?string $v) => $v !== null)));
        } catch (Throwable $e) {
            Log::warning('Role grant notice not sent', ['type' => $type, 'role_grant_request_id' => $requestId, 'exception' => $e::class]);
        }
    }
}
