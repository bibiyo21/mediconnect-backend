<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Services\PaymentSettlement;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Idempotent: it re-reads the gateway and applies under locks, so a retry or a second delivery changes nothing. */
final class ProcessPaymentWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly string $webhookId)
    {
        $this->onQueue('payments');
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 300];
    }

    public function handle(PaymentSettlement $settlement): void
    {
        $webhook = DB::table('payment_webhooks')->where('id', $this->webhookId)->where('signature_valid', true)->first(['processing_status', 'payment_id']);
        if ($webhook === null || in_array($webhook->processing_status, ['PROCESSED', 'IGNORED'], true)) {
            return;
        }
        if ($webhook->payment_id !== null) {
            $settlement->sync((string) $webhook->payment_id, ConfirmedVia::Webhook);
        }
        DB::table('payment_webhooks')->where('id', $this->webhookId)->update([
            'processing_status' => $webhook->payment_id === null ? 'IGNORED' : 'PROCESSED', 'processed_at' => now(), 'processing_error' => null,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        DB::table('payment_webhooks')->where('id', $this->webhookId)->update(['processing_status' => 'FAILED', 'processing_error' => $e === null ? null : $e::class]);
        Log::error('Payment webhook processing failed', ['metric' => 'WEBHOOK_FAILURES', 'webhook_id' => $this->webhookId]);
    }
}
