<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payouts\Exceptions\PayoutBusy;
use App\Modules\Payouts\Exceptions\PayoutRefused;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use App\Shared\Services\Fingerprint;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sets the account a doctor is paid into. Finance does it for now; no doctor-facing flow exists yet. The number is encrypted and keyed-hashed
 * (blind index) so the same number cannot be active on two doctors; it is never written to the audit log, a log line or a response.
 *
 * Changing the account is refused while an APPROVED payout exists: that payout may already have been transferred to the current account by hand,
 * and the ledger could not tell. A payout that is only a DRAFT simply fails at approval and is made again.
 *
 * A new or changed account starts PENDING (HAG-83): a different finance user must verify it (verify(), never the person who set it, never the
 * doctor or someone who works with the doctor), and nothing is paid to it until then (assertPayable()). Verification cannot be undone, and
 * a changed account is a new row that starts PENDING again. The 24 h change hold runs from when the account was set, independently: a verified
 * account is payable only when it is verified AND the hold has passed, so verifying at once does not shorten the hold. The doctor is told on
 * both steps (PayoutNotices).
 */
final class PayoutAccounts
{
    public function __construct(private readonly RecordsAudit $audit, private readonly PayoutConflicts $conflicts, private readonly PayoutNotices $notices) {}

    public function active(string $doctorProfileId): ?PayoutAccount
    {
        return PayoutAccount::query()->where('doctor_profile_id', $doctorProfileId)->where('status', 'ACTIVE')->first();
    }

    /** The blind index: stable for one bank and number, useless without the application key. */
    public static function hashOf(string $bankCode, string $number): string
    {
        return Fingerprint::of('payout-account:'.$bankCode.':'.$number);
    }

    /** @return list<string> the blind index under the current key, then each previous key (APP_PREVIOUS_KEYS), for matching stored values */
    public static function hashesOf(string $bankCode, string $number): array
    {
        return Fingerprint::allOf('payout-account:'.$bankCode.':'.$number);
    }

    /** Refuses to pay into an account no second person has verified. The one place a payout asks whether an account is verified. */
    public function assertVerified(PayoutAccount $account): void
    {
        if ($account->verified_at === null) {
            throw new PayoutRefused('payout_account_unverified', 'The doctor\'s payout account has not been verified yet. A different finance user must verify it before any payout can be made to it.');
        }
    }

    /** Refuses to pay into an account that is not verified, or that Finance changed too recently. */
    public function assertPayable(PayoutAccount $account): void
    {
        $this->assertVerified($account);
        if ($account->created_at->greaterThan(CarbonImmutable::now()->subHours((int) config('payouts.account_change_hold_hours')))) {
            throw new PayoutRefused('payout_account_recent', 'The payout account was set or changed too recently. Try again later.');
        }
    }

    /** @param array{method: string, bank_code: string, account_name: string, account_number: string} $data digits only in account_number */
    public function set(string $doctorProfileId, array $data, User $by, string $reason): PayoutAccount
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($doctorProfileId, $data, $by, $reason) {
                $doctor = DB::table('doctor_profiles')->where('id', $doctorProfileId)->lock('FOR NO KEY UPDATE')->first(['id', 'user_id']);
                abort_if($doctor === null, 404, 'Doctor not found.');
                abort_if($doctor->user_id === $by->id, 403, 'You cannot set your own payout account.');
                $this->conflicts->assertIndependent($by, $doctorProfileId);

                $hash = self::hashOf($data['bank_code'], $data['account_number']);
                $hashes = self::hashesOf($data['bank_code'], $data['account_number']);
                $current = PayoutAccount::query()->where('doctor_profile_id', $doctorProfileId)->where('status', 'ACTIVE')->lockForUpdate()->first();
                if ($current !== null && in_array($current->account_number_hash, $hashes, true)
                    && $current->method === $data['method'] && trim($current->account_name_encrypted) === trim($data['account_name'])) {
                    return $current; // exactly the same destination again: nothing to change
                }
                // The same number with another holder name or method is a change (a new row, a new hold, an audit entry), never silently ignored.
                if (DB::table('doctor_payouts')->where('doctor_profile_id', $doctorProfileId)->where('status', 'APPROVED')->exists()) {
                    throw new PayoutRefused('open_payout', 'An approved payout is waiting to be paid to the current account. If no transfer was made, cancel that payout first. If the transfer was made, record it as paid. Then change the account.');
                }
                if (PayoutAccount::query()->whereIn('account_number_hash', $hashes)->where('status', 'ACTIVE')->where('doctor_profile_id', '<>', $doctorProfileId)->exists()) {
                    throw PayoutRefused::field('account_number', 'account_in_use', 'This account is already in use for another doctor.');
                }
                $current?->forceFill(['status' => 'RETIRED', 'retired_at' => now(), 'retired_by' => $by->id])->save();

                $account = new PayoutAccount;
                $account->forceFill([
                    'doctor_profile_id' => $doctorProfileId, 'method' => $data['method'], 'bank_code' => $data['bank_code'],
                    'account_name_encrypted' => $data['account_name'], 'account_number_encrypted' => $data['account_number'],
                    'account_number_hash' => $hash, 'account_last4' => substr($data['account_number'], -4), 'status' => 'ACTIVE', 'created_by' => $by->id,
                ]);
                $account->id = (string) Str::uuid7();
                $account->save();
                $this->audit->record('payouts.account_set', 'payout_account', $account->id, [
                    'doctor_profile_id' => $doctorProfileId, 'method' => $data['method'], 'bank_code' => $data['bank_code'], 'last4' => $account->account_last4,
                    'replaced_account_id' => $current?->id, 'reason' => $reason, 'verification' => 'PENDING',
                ]);
                $this->notices->accountChanged($doctorProfileId, $account->id, $account->account_last4);

                return $account->refresh();
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PayoutBusy;
            }
            if ($e->getCode() === '23505') { // the same number set on another doctor at the same moment
                throw PayoutRefused::field('account_number', 'account_in_use', 'This account is already in use for another doctor.');
            }
            throw $e;
        }
    }

    /**
     * A second person confirms the doctor's current account (HAG-83). `$accountId` is the account the verifier looked at: if the account was
     * changed since, it is no longer the active one and nothing is verified (409 payout_account_changed), so a verification can never land on
     * a destination the verifier did not see. Takes the same doctor lock as set(), so the two are serialised. Verifying an account that is
     * already verified changes nothing and sends no notice.
     */
    public function verify(string $doctorProfileId, string $accountId, User $by, string $reason): PayoutAccount
    {
        $accountId = strtolower($accountId);
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($doctorProfileId, $accountId, $by, $reason) {
                $doctor = DB::table('doctor_profiles')->where('id', $doctorProfileId)->lock('FOR NO KEY UPDATE')->first(['id', 'user_id']);
                abort_if($doctor === null, 404, 'Doctor not found.');
                abort_if($doctor->user_id === $by->id, 403, 'You cannot verify your own payout account.');
                $this->conflicts->assertIndependent($by, $doctorProfileId);

                $current = PayoutAccount::query()->where('doctor_profile_id', $doctorProfileId)->where('status', 'ACTIVE')->lockForUpdate()->first();
                if ($current === null) {
                    throw new PayoutRefused('no_payout_account', 'The doctor has no payout account.');
                }
                abort_if($current->created_by === $by->id, 403, 'Someone else must verify this account: you set it.');
                if ($current->id !== $accountId) {
                    throw new PayoutRefused('payout_account_changed', 'The doctor\'s payout account has changed since you looked at it. Read the account again and check the new details before verifying.');
                }
                if ($current->verified_at !== null) {
                    return $current; // already verified: nothing to change
                }

                $current->forceFill(['verified_at' => now(), 'verified_by' => $by->id])->save();
                $this->audit->record('payouts.account_verified', 'payout_account', $current->id, [
                    'doctor_profile_id' => $doctorProfileId, 'last4' => $current->account_last4, 'set_by' => $current->created_by, 'reason' => $reason,
                ]);
                $this->notices->accountVerified($doctorProfileId, $current->id, $current->account_last4);

                return $current->refresh();
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PayoutBusy;
            }
            throw $e;
        }
    }
}
