<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Services\PaymentSettlement;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Asks the gateway about one payment (§24). Safe to run any number of times. */
final class VerifyPayment implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $paymentId, public readonly ConfirmedVia $via = ConfirmedVia::ServerVerify)
    {
        $this->onQueue('payments');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->paymentId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 180, 600];
    }

    public function handle(PaymentSettlement $settlement): void
    {
        $settlement->sync($this->paymentId, $this->via);
    }
}
