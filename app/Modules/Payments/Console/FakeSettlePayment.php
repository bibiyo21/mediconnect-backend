<?php

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentSettlement;
use Illuminate\Console\Command;

/** Local development: play the payer approving or declining a fake payment. Does nothing where the fake gateway is not bound. */
final class FakeSettlePayment extends Command
{
    protected $signature = 'payments:fake-settle {payment : Payment id} {status=PAID : PAID, FAILED or CANCELLED}';

    protected $description = 'Settle a fake-gateway payment (local and testing only)';

    public function handle(PaymentGatewayInterface $gateway, PaymentSettlement $settlement): int
    {
        $payment = Payment::query()->find((string) $this->argument('payment'));
        $status = PaymentStatus::tryFrom((string) $this->argument('status'));
        if (! $gateway instanceof FakePaymentGateway || $payment === null || $payment->provider_payment_id === null || $status === null) {
            $this->error('No fake payment to settle.');

            return self::FAILURE;
        }
        $gateway->settle($payment->provider_payment_id, $status);
        $settlement->sync($payment->id, ConfirmedVia::ServerVerify);
        $this->info('Payment is now '.$payment->refresh()->status->value.'.');

        return self::SUCCESS;
    }
}
