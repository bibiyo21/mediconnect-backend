<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Services\WebhookIntake;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentWebhooksController
{
    public function __construct(private readonly WebhookIntake $intake) {}

    /**
     * Payment provider webhook.
     *
     * Called by the payment provider, not by apps. Authenticated by the provider's signature over the raw body.
     *
     * @unauthenticated
     */
    public function store(Request $request, string $provider): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->keys() as $name) {
            $headers[strtolower($name)] = (string) $request->headers->get($name);
        }
        $this->intake->receive($provider, $request->getContent(), $headers);

        return ApiResponse::success(['received' => true]);
    }
}
