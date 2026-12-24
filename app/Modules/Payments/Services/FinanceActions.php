<?php

namespace App\Modules\Payments\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Exceptions\RefundNotDecidable;
use App\Modules\Payments\Jobs\ProcessRefund;
use App\Modules\Payments\Jobs\ScanRefundProof;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * The two-person actions on money owed back (D-10e, D-10f, D-10g): one asks with a reason, a different one approves. A return the provider refused
 * (set aside, cancellation or system refund, O-1) can be sent again or recorded as returned by hand. CLOSE ends an
 * entry without a usable amount; RESEND sends a refused return again; MANUAL_RETURN records that it went back another way, with proof;
 * HANDLED_OUTSIDE records that Finance dealt with a second return, or an amount that cannot be booked, outside the system (no posting).
 * The provider is asked first, outside any lock; the state is judged again under the doctor, payment and refund locks, in that order.
 */
final class FinanceActions
{
    public const CLOSE = 'CLOSE';

    public const RESEND = 'RESEND';

    public const MANUAL_RETURN = 'MANUAL_RETURN';

    public const HANDLED_OUTSIDE = 'HANDLED_OUTSIDE';

    public const METHODS = ['BANK_TRANSFER', 'E_WALLET', 'CASH', 'CHECK', 'OTHER'];

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly RefundDecisions $decisions,
        private readonly PaymentSettlement $settlement,
        private readonly SystemRefunds $refunds,
        private readonly PayoutCoverage $payouts,
        private readonly PaymentLedger $ledger,
        private readonly PaymentNotices $notices,
        private readonly RecordsAudit $audit,
    ) {}

    /**
     * What can be asked for this refund now, leaving aside who asks and whether a request is already waiting.
     *
     * @return list<'CLOSE'|'RESEND'|'MANUAL_RETURN'|'HANDLED_OUTSIDE'>
     */
    public static function possible(Refund $refund): array
    {
        return match (true) {
            // D-10g. Not while one of the returns is still on its way.
            $refund->review_reason === Refund::RETURNED_TWICE => $refund->status === 'SUCCEEDED' && $refund->returns_pending === 0 ? [self::HANDLED_OUTSIDE] : [],
            $refund->review_reason === Refund::REPORTED_AFTER_HANDLED => [self::HANDLED_OUTSIDE],
            // D-10f and O-1: money still owed that the provider refused, whether set aside, a cancellation or a system refund.
            $refund->status === 'FAILED' && $refund->amount > 0 && ($refund->decidable() || in_array($refund->reason_code, Refund::SYSTEM_REASONS, true)) => $refund->send_attempt < Refund::MAX_SUBMISSIONS ? [self::RESEND, self::MANUAL_RETURN] : [self::MANUAL_RETURN],
            ! $refund->setAside(), $refund->amount === 0 && $refund->handled_outside_at !== null => [],
            $refund->amount === 0 && $refund->reported_amount !== null && in_array($refund->status, ['REQUESTED', 'REJECTED', 'CLOSED'], true) => [self::HANDLED_OUTSIDE],
            $refund->amount === 0 && $refund->reported_amount === null && in_array($refund->status, ['REQUESTED', 'REJECTED'], true) => [self::CLOSE],
            default => [],
        };
    }

    /** @param array{action: string, reason: string, method?: string, reference?: string, returned_on?: string} $data */
    public function request(string $refundId, User $staff, array $data, ?UploadedFile $proof): Refund
    {
        $action = $data['action'];
        $this->gateway->assertAvailable();
        $refund = $this->judge($refundId, $staff, $action);
        $this->askProvider($refund, $action);

        $id = (string) Str::uuid7();
        $manual = $action === self::MANUAL_RETURN;
        $row = ['id' => $id, 'refund_id' => $refundId, 'action' => $action, 'reason' => $data['reason'], 'requested_by' => $staff->id];
        $contents = null;
        if ($action === self::HANDLED_OUTSIDE) {
            $row += ['reference' => $data['reference'] ?? null, 'returned_on' => $data['returned_on'] ?? null];
        }
        if ($manual) {
            $contents = (string) file_get_contents((string) $proof?->getRealPath());
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
            if (! is_string($mime) || ! in_array($mime, (array) config('mediconnect.credentials.mime_types'), true)) {
                throw ValidationException::withMessages(['proof' => ['Upload a PDF, JPEG or PNG file.']]);
            }
            $row += ['method' => $data['method'] ?? null, 'reference' => $data['reference'] ?? null, 'returned_on' => $data['returned_on'] ?? null,
                'proof_path' => "refund-proofs/{$refundId}/{$id}.bin", 'proof_mime' => $mime, 'proof_size' => strlen($contents), 'proof_scan_status' => 'PENDING_SCAN'];
        }

        $record = function (Refund $locked, Payment $payment) use ($action, $row, $contents) {
            $this->assertPossible($locked, $action);
            if (DB::table('refund_actions')->where('refund_id', $locked->id)->where('status', 'PENDING')->exists()) {
                throw new RefundNotDecidable('action_pending', 'A request for this refund is already waiting for a second person.');
            }
            if ($contents !== null) {
                $this->assertNotPaidOut($locked, $payment);
                $this->disk()->put($row['proof_path'], Crypt::encryptString($contents));
            }
            if ($action === self::HANDLED_OUTSIDE) {
                $row['returns_covered'] = $locked->returns_seen;
                $row['reported_amount'] = $locked->reported_amount;
                $row['reported_currency'] = $locked->reported_currency;
            }
            DB::table('refund_actions')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('refunds.action_requested', 'refund', $locked->id, ['action_id' => $row['id'], 'action' => $action, 'reason' => $row['reason']]
                + array_intersect_key($row, ['reported_amount' => true, 'reported_currency' => true]));
        };
        try {
            $this->locked($refund->payment_id, $refundId, $record);
        } catch (Throwable $e) {
            // The proof is stored before its row: without the row it would be a file nobody owns.
            if (isset($row['proof_path'])) {
                $this->deleteObject($row['proof_path']);
            }
            throw $e;
        }
        if ($manual) {
            ScanRefundProof::dispatch($id)->afterCommit();
        }

        return Refund::query()->findOrFail($refundId);
    }

    public function approve(string $refundId, string $actionId, User $staff, string $note): Refund
    {
        $this->gateway->assertAvailable();
        $row = $this->row($refundId, $actionId);
        $action = (string) $row->action;
        $refund = $this->judge($refundId, $staff, $action, $row);
        $this->askProvider($refund, $action);

        $changed = null;
        $this->locked($refund->payment_id, $refundId, function (Refund $refund, Payment $payment) use ($actionId, $action, $staff, $note, &$changed) {
            $row = DB::table('refund_actions')->where('id', $actionId)->lockForUpdate()->first();
            $this->assertWaiting($row ?? abort(404, 'Request not found.'));
            $named = $action === self::HANDLED_OUTSIDE ? ['reported_amount' => $refund->reported_amount, 'reported_currency' => $refund->reported_currency] : [];
            if ($this->amountChanged($refund, $row)) {
                $changed = ['action_id' => $actionId, 'asked_amount' => $row->reported_amount, 'asked_currency' => $row->reported_currency, ...$named];

                return;
            }
            $this->assertPossible($refund, $action);
            $this->assertMakerStillMay((string) $row->requested_by, $refund, $payment);
            match ($action) {
                self::CLOSE => $this->close($refund, $payment, $staff),
                self::RESEND => $this->resend($refund),
                self::HANDLED_OUTSIDE => $this->handledOutside($refund, $payment, $staff, (int) $row->returns_covered),
                default => $this->recordReturn($refund, $payment, $row),
            };
            $this->decide($actionId, 'APPROVED', $staff->id, $note);
            // With nothing named any more, this is the only trace of the amount that was handled (review 6P-10 n-6).
            $named += $action === self::HANDLED_OUTSIDE ? ['handled_amount' => $refund->handled_amount, 'handled_currency' => $refund->handled_currency] : [];
            $this->audit->record('refunds.action_approved', 'refund', $refund->id, ['action_id' => $actionId, 'action' => $action, 'amount' => $refund->amount, 'reason' => $note] + $named);
        });
        // Outside the transaction: the refusal itself must stay on record.
        if ($changed !== null) {
            $this->audit->record('refunds.action_amount_changed', 'refund', $refundId, $changed);
            throw new RefundNotDecidable('amount_changed', 'The provider now names a different amount. Reject the request and ask again.');
        }

        return Refund::query()->findOrFail($refundId);
    }

    /** Turns a request down, or takes back your own. Nothing moves. */
    public function reject(string $refundId, string $actionId, User $staff, string $note): Refund
    {
        $row = $this->row($refundId, $actionId);
        $refund = Refund::query()->findOrFail($refundId);
        abort_if($this->decisions->conflicted($refund, Payment::query()->findOrFail($refund->payment_id), $staff), 403, 'Someone else must decide this refund: you are part of the cancellation, the appointment or the money.');
        $this->locked($refund->payment_id, $refundId, function (Refund $refund) use ($row, $staff, $note) {
            if ($this->decide($row->id, 'REJECTED', $staff->id, $note) === 0) {
                throw new RefundNotDecidable('already_decided', 'This request was already decided.');
            }
            $this->audit->record('refunds.action_rejected', 'refund', $refund->id, ['action_id' => $row->id, 'action' => $row->action, 'reason' => $note]);
        });

        return $refund->refresh();
    }

    /** @return array{contents: string, mime: string, name: string} only a CLEAN proof; the read is audited */
    public function proof(string $refundId, string $actionId, User $staff): array
    {
        $row = $this->row($refundId, $actionId);
        $refund = Refund::query()->findOrFail($refundId);
        // The proof may show bank details: someone with a part in the money does not read it.
        abort_if($this->decisions->conflicted($refund, Payment::query()->findOrFail($refund->payment_id), $staff), 403, 'Someone else must decide this refund: you are part of the cancellation, the appointment or the money.');
        abort_if($row->proof_path === null, 404, 'Proof not found.');
        if ($row->proof_scan_status !== 'CLEAN') {
            throw new RefundNotDecidable('proof_not_available', 'This proof has not passed the malware scan.');
        }
        $this->audit->record('refunds.proof_read', 'refund', $refundId, ['action_id' => $actionId]);
        $extension = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$row->proof_mime] ?? 'bin';

        return ['contents' => $this->contents((string) $row->proof_path), 'mime' => (string) $row->proof_mime, 'name' => "refund-proof-{$actionId}.{$extension}"];
    }

    public function contents(string $path): string
    {
        return Crypt::decryptString((string) $this->disk()->get($path));
    }

    public function deleteObject(string $path): void
    {
        try {
            $this->disk()->delete($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function row(string $refundId, string $actionId): stdClass
    {
        return DB::table('refund_actions')->where('id', $actionId)->where('refund_id', $refundId)->first() ?? abort(404, 'Request not found.');
    }

    /** Who may, and whether the state allows it, before the provider is asked. Judged again under lock. */
    private function judge(string $refundId, User $staff, string $action, ?stdClass $row = null): Refund
    {
        $refund = Refund::query()->find($refundId) ?? abort(404, 'Refund not found.');
        $payment = Payment::query()->findOrFail($refund->payment_id);
        abort_if($this->decisions->conflicted($refund, $payment, $staff), 403, 'Someone else must decide this refund: you are part of the cancellation, the appointment or the money.');
        if ($row !== null) {
            abort_if($row->requested_by === $staff->id, 403, 'A second person must approve: you made this request.');
            $this->assertWaiting($row);
            if ($action === self::MANUAL_RETURN && $row->proof_scan_status !== 'CLEAN') {
                throw new RefundNotDecidable('proof_not_available', 'The proof has not passed the malware scan.');
            }
        }
        // With another amount than was asked about, the approval answers that instead (review 6P-9 m-3).
        if ($row === null || ! $this->amountChanged($refund, $row)) {
            $this->assertPossible($refund, $action);
        }
        if ($payment->provider !== $this->gateway->key()) {
            throw new RefundNotDecidable('payment_not_refundable', 'The payment can no longer be handled here.');
        }

        return $refund;
    }

    private function assertWaiting(stdClass $row): void
    {
        if ($row->status === 'REJECTED' && $row->decided_by === null) {
            // Nobody decided it: the system did, because the refund moved on (review 6P-9 n-3).
            throw new RefundNotDecidable('not_applicable', 'The system withdrew this request. '.$row->decision_note);
        }
        if ($row->status !== 'PENDING') {
            throw new RefundNotDecidable('already_decided', 'This request was already decided.');
        }
    }

    /** Whether the provider names another amount, or none any more, than when HANDLED_OUTSIDE was asked for. */
    private function amountChanged(Refund $refund, stdClass $row): bool
    {
        return $row->action === self::HANDLED_OUTSIDE
            && [$row->reported_amount === null ? null : (int) $row->reported_amount, $row->reported_currency] !== [$refund->reported_amount, $refund->reported_currency];
    }

    /** Review 6P-6 m-5: a request counts only while its maker is still active, holds `refunds.approve` and has no part in the money. */
    private function assertMakerStillMay(string $userId, Refund $refund, Payment $payment): void
    {
        $maker = User::query()->find($userId);
        if ($maker === null || $maker->status !== UserStatus::Active || ! $maker->can('refunds.approve') || $this->decisions->conflicted($refund, $payment, $maker)) {
            throw new RefundNotDecidable('requester_not_eligible', 'The person who made this request can no longer ask for it. Reject it and make a new request.');
        }
    }

    private function assertPossible(Refund $refund, string $action): void
    {
        if ($action === self::CLOSE && $refund->amount > 0) {
            throw new RefundNotDecidable('amount_received', 'Money was received, so this entry cannot be closed. It must be returned.');
        }
        if ($action === self::CLOSE && $refund->reported_amount !== null) {
            throw new RefundNotDecidable('amount_reported', 'The provider named an amount for this payment, so this entry cannot be closed.');
        }
        if (! in_array($action, self::possible($refund), true)) {
            throw new RefundNotDecidable('not_applicable', 'This cannot be done for the refund in its present state.');
        }
    }

    /** D-10e: money the provider now reports is recorded instead. D-10f: a return the provider holds after all is followed instead. */
    private function askProvider(Refund $refund, string $action): void
    {
        if ($action === self::CLOSE) {
            if ($this->settlement->recordLateAmount($refund->payment_id)) {
                throw new RefundNotDecidable('amount_received', 'The provider now reports money for this payment. It must be returned.');
            }

            return;
        }
        if ($action === self::HANDLED_OUTSIDE) {
            // An amount that has become usable is booked and returned instead (D-10e).
            if ($refund->amount > 0) {
                $this->refunds->recordReturns($refund->id);
            } elseif ($this->settlement->recordLateAmount($refund->payment_id)) {
                throw new RefundNotDecidable('amount_received', 'The provider now reports money for this payment. It must be returned.');
            }

            return;
        }
        if ($this->refunds->adopt($refund->id)) {
            throw new RefundNotDecidable('provider_has_refund', 'The payment provider has this refund after all. Nothing else may be sent.');
        }
    }

    private function close(Refund $refund, Payment $payment, User $staff): void
    {
        if ($this->ledger->heldInSuspense($payment->id, $refund->currency) !== 0) {
            throw new RefundNotDecidable('amount_received', 'Money was received, so this entry cannot be closed. It must be returned.');
        }
        $refund->forceFill(['status' => 'CLOSED', 'approved_by' => $staff->id, 'approved_at' => now(), 'rejected_by' => null, 'rejected_at' => null, ...$refund->review(null)])->save();
        $this->notices->checked($payment);
    }

    /** D-10g: clears the flag and settles an entry that cannot be booked. No posting, no debt, no refund. A zero entry's patient is told once. */
    private function handledOutside(Refund $refund, Payment $payment, User $staff, int $covered): void
    {
        if (($refund->returns_seen & ~$covered) !== 0) {
            throw new RefundNotDecidable('new_return', 'Another return has appeared since this was asked. Reject the request and ask again.');
        }
        $zero = $refund->amount === 0;
        $alreadyClosed = $refund->status === 'CLOSED';
        $refund->forceFill(['handled_outside_at' => now(), 'returns_handled' => $covered,
            'watch_until' => now()->addDays(Refund::WATCH_DAYS), ...$this->refunds->reviewLeft($refund)]
            + ($zero ? ['status' => 'CLOSED', 'approved_by' => $staff->id, 'approved_at' => now(), 'rejected_by' => null, 'rejected_at' => null,
                // Nothing named any more: what was handled before stays on record.
                'handled_amount' => $refund->reported_amount ?? $refund->handled_amount,
                'handled_currency' => $refund->reported_amount === null ? $refund->handled_currency : $refund->reported_currency] : []))->save();
        if ($zero && ! $alreadyClosed) {
            $this->notices->checked($payment);
        }
    }

    private function resend(Refund $refund): void
    {
        $next = $refund->send_attempt + 1;
        $refund->forceFill(['status' => 'APPROVED', 'send_attempt' => $next, 'followed_attempt' => $next, 'resent_at' => now(),
            'watch_until' => now()->addDays(Refund::WATCH_DAYS), 'provider_refund_id' => null, ...$refund->review(null)])->save();
        DB::afterCommit(function () use ($refund) {
            ProcessRefund::dispatchOrReport($refund->id);
        });
    }

    private function recordReturn(Refund $refund, Payment $payment, stdClass $row): void
    {
        if ($row->proof_scan_status !== 'CLEAN') {
            throw new RefundNotDecidable('proof_not_available', 'The proof has not passed the malware scan.');
        }
        $this->assertNotPaidOut($refund, $payment);
        $refund->forceFill(['returned_manually_at' => now(), 'returns_seen' => $refund->returns_seen | 1]);
        $this->refunds->book($refund, $payment, (string) $row->id, byHand: true);
    }

    /**
     * Returning a cancellation refund by hand releases the doctor's share, so the payout guard runs first, under the doctor's lock. (A refund
     * sent again passes the same guard in SystemRefunds; other refunds release no share.)
     */
    private function assertNotPaidOut(Refund $refund, Payment $payment): void
    {
        if (in_array($refund->reason_code, Refund::CANCELLATION_REASONS, true) && $this->payouts->refusal($payment->id, $refund) !== null) {
            throw new RefundNotDecidable(PayoutCoverage::REASON, 'The doctor may already have been paid this money. It cannot be recorded as returned here.');
        }
    }

    private function decide(string $actionId, string $status, string $userId, string $note): int
    {
        return DB::table('refund_actions')->where('id', $actionId)->where('status', 'PENDING')
            ->update(['status' => $status, 'decided_by' => $userId, 'decided_at' => now(), 'decision_note' => $note, 'updated_at' => now()]);
    }

    /** @param callable(Refund, Payment): void $apply */
    private function locked(string $paymentId, string $refundId, callable $apply): void
    {
        try {
            LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), function () use ($paymentId, $refundId, $apply) {
                // Doctor, then payment, then refund: the order of every refund path.
                $doctor = $this->payouts->doctorOf($paymentId);
                if ($doctor !== null) {
                    $this->payouts->lockDoctor($doctor);
                }
                $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
                $apply(Refund::query()->whereKey($refundId)->lockForUpdate()->firstOrFail(), $payment);
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('mediconnect.credentials.disk'));
    }
}
