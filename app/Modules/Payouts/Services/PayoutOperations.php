<?php

namespace App\Modules\Payouts\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\DoctorPayable;
use App\Modules\Payouts\Exceptions\PayoutBusy;
use App\Modules\Payouts\Exceptions\PayoutRefused;
use App\Modules\Payouts\Models\DoctorPayout;
use App\Modules\Payouts\Models\PayoutAccount;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Manual payouts with maker-checker (D-08, docs/financial-ledger.md §3.3). Creating a payout reserves its amount in the ledger, under a
 * row lock on the doctor, so two payouts together can never be more than the withdrawable balance. Approval moves no money. Marking it
 * paid records the transfer Finance made by hand. Cancelling before that returns the reserve. A payout is never approved by its creator
 * (also a CHECK in PostgreSQL) nor touched by the doctor it pays.
 */
final class PayoutOperations
{
    public function __construct(
        private readonly DoctorPayable $ledger,
        private readonly PayoutAccounts $accounts,
        private readonly PayoutConflicts $conflicts,
        private readonly RecordsAudit $audit,
    ) {}

    /** What the doctor could be paid now, without locking: for a screen, never to decide a write. */
    public function withdrawable(string $doctorProfileId): int
    {
        return $this->ledger->withdrawable($doctorProfileId, (string) config('payouts.currency'), $this->heldBefore());
    }

    /**
     * The same amount split into its completed-appointment and kept-money parts (docs/financial-ledger.md §3.3).
     *
     * @return array{completed: int, kept: int, on_hold: int, open_refunds: int}
     */
    public function withdrawableParts(string $doctorProfileId): array
    {
        return $this->ledger->withdrawableParts($doctorProfileId, (string) config('payouts.currency'), $this->heldBefore());
    }

    public function create(string $doctorProfileId, int $amount, User $maker): DoctorPayout
    {
        $currency = (string) config('payouts.currency');

        return $this->transact(function () use ($doctorProfileId, $amount, $maker, $currency) {
            $doctor = DB::table('doctor_profiles')->where('id', $doctorProfileId)->lock('FOR NO KEY UPDATE')->first(['id', 'user_id']);
            abort_if($doctor === null, 404, 'Doctor not found.');
            abort_if($doctor->user_id === $maker->id, 403, 'You cannot create a payout to yourself.');
            $this->conflicts->assertIndependent($maker, $doctorProfileId);

            $account = $this->accounts->active($doctorProfileId);
            if ($account === null) {
                throw new PayoutRefused('no_payout_account', 'The doctor has no payout account.');
            }
            $this->accounts->assertPayable($account);
            $minimum = (int) config('payouts.minimum_amount');
            if ($amount < $minimum) {
                throw PayoutRefused::field('amount', 'below_minimum', "The amount is below the minimum payout of {$minimum} minor units.");
            }
            $available = $this->ledger->withdrawable($doctorProfileId, $currency, $this->heldBefore());
            if ($amount > $available) {
                throw PayoutRefused::field('amount', 'exceeds_withdrawable', 'The amount is more than the doctor can be paid now.');
            }

            $payout = new DoctorPayout;
            $payout->forceFill([
                'doctor_profile_id' => $doctorProfileId, 'payout_account_id' => $account->id, 'net_amount' => $amount,
                'currency' => $currency, 'status' => 'DRAFT', 'created_by' => $maker->id,
            ]);
            $payout->id = (string) Str::uuid7();
            $payout->save();
            $this->ledger->reserve($payout->id, $doctorProfileId, $amount, $currency);
            $this->audit->record('payouts.created', 'doctor_payout', $payout->id, ['doctor_profile_id' => $doctorProfileId, 'amount' => $amount, 'currency' => $currency, 'payout_account_id' => $account->id]);

            return $payout->refresh();
        });
    }

    public function approve(string $payoutId, User $checker, string $note, ?string $expectedStatus = null): DoctorPayout
    {
        return $this->transact(function () use ($payoutId, $checker, $note, $expectedStatus) {
            $this->lockDoctorOf($payoutId);
            $payout = $this->lockOpen($payoutId, ['DRAFT'], 'Only a payout waiting for approval can be approved.', $expectedStatus);
            abort_if($payout->created_by === $checker->id, 403, 'Someone else must approve this payout: you created it.');
            $this->assertNotPayee($payout, $checker);
            $this->conflicts->assertIndependent($checker, $payout->doctor_profile_id);
            $this->assertSameAccount($payout);

            $payout->forceFill(['status' => 'APPROVED', 'approved_by' => $checker->id, 'approved_at' => now(), 'approval_note' => $note, 'version' => $payout->version + 1])->save();
            $this->audit->record('payouts.approved', 'doctor_payout', $payout->id, ['doctor_profile_id' => $payout->doctor_profile_id, 'amount' => $payout->net_amount, 'reason' => $note]);

            return $payout;
        });
    }

    public function markPaid(string $payoutId, User $by, string $bankReference, ?string $expectedStatus = null): DoctorPayout
    {
        $reference = strtoupper(trim($bankReference));

        return $this->transact(function () use ($payoutId, $by, $reference, $expectedStatus) {
            $this->lockDoctorOf($payoutId);
            $payout = $this->lockOpen($payoutId, ['APPROVED'], 'Only an approved payout can be marked paid.', $expectedStatus);
            $this->assertNotPayee($payout, $by);
            $this->conflicts->assertIndependent($by, $payout->doctor_profile_id);
            $this->assertSameAccount($payout);
            if (DoctorPayout::query()->where('external_reference', $reference)->exists()) {
                throw PayoutRefused::field('bank_reference', 'reference_in_use', 'This bank reference is already recorded on another payout.');
            }

            $this->ledger->settle($payout->id, $payout->doctor_profile_id, $payout->net_amount, $payout->currency, $reference);
            $payout->forceFill(['status' => 'PAID', 'paid_by' => $by->id, 'paid_at' => now(), 'external_reference' => $reference, 'version' => $payout->version + 1])->save();
            $this->audit->record('payouts.paid', 'doctor_payout', $payout->id, ['doctor_profile_id' => $payout->doctor_profile_id, 'amount' => $payout->net_amount]);

            return $payout;
        }, reference: true);
    }

    public function cancel(string $payoutId, User $by, string $reason, string $expectedStatus): DoctorPayout
    {
        return $this->transact(function () use ($payoutId, $by, $reason, $expectedStatus) {
            $payout = $this->lockOpen($payoutId, DoctorPayout::OPEN, 'Only a payout that is not yet paid can be cancelled.', $expectedStatus);
            $this->assertNotPayee($payout, $by);

            $this->ledger->release($payout->id, $payout->doctor_profile_id, $payout->net_amount, $payout->currency);
            $payout->forceFill(['status' => 'CANCELLED', 'cancelled_by' => $by->id, 'cancelled_at' => now(), 'cancel_reason' => $reason, 'version' => $payout->version + 1])->save();
            $this->audit->record('payouts.cancelled', 'doctor_payout', $payout->id, ['doctor_profile_id' => $payout->doctor_profile_id, 'amount' => $payout->net_amount, 'reason' => $reason]);

            return $payout;
        });
    }

    /**
     * Takes the doctor row lock first (the order create and the account change use too), so an account change and an approval or a payment
     * are serialised: whichever commits second sees the other. Locks are always doctor, then payout; never the reverse.
     */
    private function lockDoctorOf(string $payoutId): void
    {
        $doctorId = DoctorPayout::query()->whereKey($payoutId)->value('doctor_profile_id');
        abort_if(! is_string($doctorId), 404, 'Payout not found.');
        DB::table('doctor_profiles')->where('id', $doctorId)->lock('FOR NO KEY UPDATE')->first(['id']);
    }

    /** @param list<string> $allowed */
    private function lockOpen(string $payoutId, array $allowed, string $message, ?string $expectedStatus = null): DoctorPayout
    {
        $payout = DoctorPayout::query()->whereKey($payoutId)->lockForUpdate()->first();
        abort_if($payout === null, 404, 'Payout not found.');
        // The status the operator saw, checked under this same row lock: a stale page must never act on a payout that has moved on.
        if ($expectedStatus !== null && $expectedStatus !== $payout->status) {
            throw PayoutRefused::statusChanged($payout->status);
        }
        if (! in_array($payout->status, $allowed, true)) {
            throw new PayoutRefused('invalid_state', $message);
        }

        return $payout;
    }

    private function assertNotPayee(DoctorPayout $payout, User $user): void
    {
        $payee = DB::table('doctor_profiles')->where('id', $payout->doctor_profile_id)->value('user_id');
        abort_if($payee === $user->id, 403, 'You cannot act on a payout to yourself.');
    }

    /**
     * The money goes to the account the payout names, and it must be a verified one (HAG-83). Changing the account is refused while a payout is APPROVED (PayoutAccounts::set), so this
     * can only fail for a DRAFT (cancel it and make a new one) or for data from before that rule. The message never tells the operator to
     * cancel an APPROVED payout blindly: cancelling releases the money, and if the transfer was already made Finance would pay twice.
     */
    private function assertSameAccount(DoctorPayout $payout): void
    {
        $account = PayoutAccount::query()->whereKey($payout->payout_account_id)->first();
        if ($account === null || $account->status !== 'ACTIVE') {
            $message = $payout->status === 'APPROVED'
                ? 'The doctor\'s payout account is no longer the one this payout names. Do not make a new transfer yet: first check with the bank whether the transfer to the original account was made. If it was, do not cancel this payout (that would release the money to be paid again): report it so it can be reconciled by hand. If it was not, cancel this payout and make a new one.'
                : 'The doctor\'s payout account has changed since this payout was made. Cancel it and make a new one.';
            throw new PayoutRefused('payout_account_changed', $message);
        }
        $this->accounts->assertVerified($account); // an account can only be verified once, so this fails only for data from before verification existed
    }

    /** Money becomes payable this many days after the terminal event (completion, cancellation or no-show). */
    private function heldBefore(): CarbonImmutable
    {
        return CarbonImmutable::now()->subDays((int) config('payouts.hold_days_after_completion'));
    }

    /**
     * One transaction that waits only briefly for a competing lock (then 409 CONCURRENT_MODIFICATION, retry with the same key).
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function transact(\Closure $work, bool $reference = false): mixed
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), $work);
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PayoutBusy;
            }
            if ($reference && $e->getCode() === '23505') { // the same bank reference recorded on two payouts at once
                throw PayoutRefused::field('bank_reference', 'reference_in_use', 'This bank reference is already recorded on another payout.');
            }
            throw $e;
        }
    }
}
