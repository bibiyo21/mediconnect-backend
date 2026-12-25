<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Appointments\Contracts\AppointmentPaymentOffer;
use App\Modules\Appointments\Contracts\CancellationRefunds;
use App\Modules\Appointments\Contracts\ClinicPayments;
use App\Modules\Appointments\Contracts\OnlinePayments;
use App\Modules\Payments\Console\FakeSettlePayment;
use App\Modules\Payments\Contracts\DoctorPayable;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\Gateways\DisabledPaymentGateway;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use App\Modules\Payments\Services\CancellationRefundRequests;
use App\Modules\Payments\Services\ClinicPaymentRecords;
use App\Modules\Payments\Services\DoctorPayableLedger;
use App\Modules\Payments\Services\HeldOnlinePayments;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Shared\Services\Fingerprint;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Payments (increment 6.2). No real provider yet (D-05): the fake adapter in local and testing, otherwise disabled. */
final class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AppointmentPaymentOffer::class, PaymentCheckout::class);
        $this->app->bind(OnlinePayments::class, HeldOnlinePayments::class);
        $this->app->bind(CancellationRefunds::class, CancellationRefundRequests::class);
        $this->app->bind(DoctorPayable::class, DoctorPayableLedger::class);
        $this->app->bind(ClinicPayments::class, ClinicPaymentRecords::class);

        $this->app->bind(PaymentGatewayInterface::class, function () {
            if (config('payments.driver') !== 'fake' || ! $this->app->environment('local', 'testing')) {
                return new DisabledPaymentGateway;
            }
            $secret = (string) config('payments.fake.webhook_secret');

            return new FakePaymentGateway($secret !== '' ? $secret : hash_hmac('sha256', 'fake-payment-webhooks', (string) config('app.key')),
                (int) config('payments.webhook_tolerance_seconds'));
        });
    }

    public function boot(): void
    {
        $who = fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? Fingerprint::ip($request->ip()));
        RateLimiter::for('payment-write', fn (Request $request) => Limit::perMinute((int) config('payments.limits.write_per_minute'))->by('payment-write:'.$who($request)));
        RateLimiter::for('payment-read', fn (Request $request) => Limit::perMinute((int) config('payments.limits.read_per_minute'))->by('payment-read:'.$who($request)));
        RateLimiter::for('payment-webhooks', fn (Request $request) => Limit::perMinute((int) config('payments.limits.webhooks_per_minute'))->by('payment-webhooks:'.Fingerprint::ip($request->ip())));

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([FakeSettlePayment::class]);
        }
    }
}
