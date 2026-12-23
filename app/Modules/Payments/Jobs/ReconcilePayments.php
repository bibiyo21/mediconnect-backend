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

    private const REFUNDS = 1000;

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
        // One query for every refund; `due` says who and how often. Those held back by a payout go last, so they never crowd out the rest.
        Refund::query()->due()->orderByRaw("(status = 'APPROVED' AND needs_review_at IS NOT NULL), updated_at")->limit(self::REFUNDS)->pluck('id')
            ->each(function ($id) {
                ProcessRefund::dispatch((string) $id);
            });
    }
}
