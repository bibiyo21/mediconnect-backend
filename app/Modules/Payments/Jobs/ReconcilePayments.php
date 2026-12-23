<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The safety net (§14.4): re-checks unfinished payments and restarts webhook and refund work whose job was lost. It only dispatches
 * idempotent jobs, so one bad payment cannot stop the others.
 */
final class ReconcilePayments implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const BATCH = 200;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue('payments');
    }

    public function handle(): void
    {
        $before = now()->subMinutes((int) config('payments.reconcile_after_minutes'));

        DB::table('payments')->whereIn('status', PaymentStatus::open())->where('created_at', '<=', $before)
            ->where(fn ($q) => $q->whereNull('last_verified_at')->orWhere('last_verified_at', '<=', $before))
            ->orderByRaw('last_verified_at NULLS FIRST, created_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                VerifyPayment::dispatch((string) $id, ConfirmedVia::Reconciliation);
            });
        // Money can still arrive on a payment that was closed; a lost webhook must not lose it.
        DB::table('payments')->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value, PaymentStatus::Cancelled->value])
            ->whereNotNull('provider_payment_id')->whereNull('failure_code')
            ->where('expires_at', '>', now()->subHours((int) config('payments.late_check_hours')))
            ->where(fn ($q) => $q->whereNull('last_verified_at')->orWhere('last_verified_at', '<=', now()->subHour()))
            ->orderByRaw('last_verified_at NULLS FIRST, created_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                VerifyPayment::dispatch((string) $id, ConfirmedVia::Reconciliation);
            });
        // Review 6P-6 M-2: an entry without an amount, open or closed, is asked about hourly for 30 days, in case the webhook is lost.
        DB::table('payments as p')->join('refunds as r', 'r.payment_id', '=', 'p.id')
            ->where('r.reason_code', 'SERVICE_ISSUE')->where('r.reason_note', Payment::AMOUNT_MISMATCH)->where('r.amount', 0)
            ->whereIn('r.status', ['REQUESTED', 'CLOSED'])->whereNotNull('p.provider_payment_id')
            ->whereRaw('COALESCE(r.approved_at, r.created_at) > ?', [now()->subDays(30)])
            ->where(fn ($q) => $q->whereNull('p.last_verified_at')->orWhere('p.last_verified_at', '<=', now()->subHour()))
            ->orderByRaw('p.last_verified_at NULLS FIRST, p.created_at')->limit(self::BATCH)->pluck('p.id')
            ->each(function ($id) {
                VerifyPayment::dispatch((string) $id, ConfirmedVia::Reconciliation);
            });
        DB::table('payment_webhooks')->where('signature_valid', true)->whereIn('processing_status', ['RECEIVED', 'FAILED'])->where('received_at', '<=', $before)
            ->orderBy('received_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessPaymentWebhook::dispatch((string) $id);
            });
        Refund::query()->sendable()->whereIn('status', ['APPROVED', 'PROCESSING'])
            ->whereNull('needs_review_at')->where('updated_at', '<=', $before)
            ->orderBy('updated_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
        // D-10f: a settled refund that could still go back twice (sent more than once, or made another way) is checked for a month.
        Refund::query()->whereIn('status', ['SUCCEEDED', 'FAILED'])->where('watch_until', '>', now())
            ->where(fn ($q) => $q->where('send_attempt', '>', 1)->orWhereNotNull('returned_manually_at'))
            ->where(fn ($q) => $q->whereNull('review_reason')->orWhere('review_reason', '<>', Refund::RETURNED_TWICE))
            ->where('updated_at', '<=', now()->subHour())->orderBy('updated_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
        // Review 6P-8 M-1: a settled refund with a second return still on its way is asked about until the provider sends or refuses it.
        Refund::query()->whereIn('status', ['SUCCEEDED', 'FAILED'])->where('returns_pending', '<>', 0)
            ->where('updated_at', '<=', now()->subHour())->orderBy('updated_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
        // A flagged refund the provider still has on its way is asked about daily, so a late confirmation is not lost (review 6P-6 m-2).
        Refund::query()->sendable()->where('status', 'PROCESSING')->whereNotNull('needs_review_at')
            ->where('updated_at', '<=', now()->subDay())->orderBy('updated_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
        // Still APPROVED but flagged: held back at send because the doctor's share may sit in a payout (the only flag an APPROVED refund gets).
        // send() re-checks under the doctor's lock and sends it once that payout is cancelled. Its own batch, so these never crowd out the rest.
        Refund::query()->sendable()->where('status', 'APPROVED')->whereNotNull('needs_review_at')
            ->orderBy('needs_review_at')->limit(self::BATCH)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
    }
}
