<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Notifications\Contracts\SendsNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a doctor when the account they are paid into is set, changed or verified (HAG-83). This notice is the only way the doctor can see a
 * redirected payout in time to object, so it also goes out as a push (the owner chose "notify the doctor"). The in-app text has the last four
 * digits; the push text is the same generic sentence for every event, with no digits, no holder name and no bank (§18.3: a lock screen). The
 * in-app notice is stored in the caller's transaction; the push is queued after commit, so a push failure happens later, on the queue, and can
 * neither undo nor block the account change. A failure to store the notice is logged without any account data and is contained in its own
 * savepoint. Doctors cannot switch these pushes off: they belong to no PushPreferenceGroups group.
 */
final class PayoutNotices
{
    /** What a lock screen shows, for both events: nothing that identifies the account. */
    public const PUSH_TITLE = 'Payout account update';

    public const PUSH_BODY = 'Your payout account was updated. Open MediConnect to review it. Contact support if you did not expect this.';

    public function __construct(private readonly SendsNotifications $notifications) {}

    public function accountChanged(string $doctorProfileId, string $accountId, string $last4): void
    {
        $this->send($doctorProfileId, $accountId, 'payouts.account_changed', 'Payout account changed',
            "The account you are paid into was set or changed to one ending in {$last4}. A second person must verify it before it can be paid. If you did not expect this, contact support.");
    }

    public function accountVerified(string $doctorProfileId, string $accountId, string $last4): void
    {
        $this->send($doctorProfileId, $accountId, 'payouts.account_verified', 'Payout account verified',
            "The account ending in {$last4} was verified for your payouts. If you did not expect this, contact support.");
    }

    private function send(string $doctorProfileId, string $accountId, string $type, string $title, string $body): void
    {
        try {
            $userId = DB::table('doctor_profiles')->where('id', $doctorProfileId)->value('user_id');
            if (! is_string($userId)) {
                return;
            }
            // A savepoint inside the caller's transaction: the notice commits with the change, or, if it fails, only the notice is dropped.
            DB::transaction(fn () => $this->notifications->notify($userId, $type, $title, $body, [
                'doctor_profile_id' => $doctorProfileId, 'payout_account_id' => $accountId, 'push_title' => self::PUSH_TITLE, 'push_body' => self::PUSH_BODY,
                // The only warning in time to object to a redirected payout: also sent to a phone that was not opened lately.
                'push_always' => '1',
            ]));
        } catch (Throwable $e) {
            Log::warning('Payout account notice not sent', ['type' => $type, 'doctor_profile_id' => $doctorProfileId, 'exception' => $e::class]);
        }
    }
}
