<?php

use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\Gateways\FakePaymentGateway;
use Illuminate\Testing\TestResponse;

function fake_gateway(): FakePaymentGateway
{
    $gateway = app(PaymentGatewayInterface::class);
    expect($gateway)->toBeInstanceOf(FakePaymentGateway::class);

    return $gateway;
}

/** Delivers a webhook with exactly these raw bytes and signature header, as the provider would (no session, no token). */
function post_webhook(string $body, ?string $signature, string $provider = 'fake'): TestResponse
{
    app('auth')->forgetGuards();
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($signature !== null) {
        $server['HTTP_X_FAKE_SIGNATURE'] = $signature;
    }

    return test()->call('POST', "/api/v1/payments/webhooks/{$provider}", [], [], [], $server, $body);
}
