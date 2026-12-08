<?php

namespace App\Modules\Payments\Services;

use App\Modules\Audit\Contracts\RecordsSecurityEvents;
use App\Modules\Audit\Enums\SecurityEventType;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\GatewayEvent;
use App\Modules\Payments\Exceptions\InvalidWebhookSignature;
use App\Modules\Payments\Jobs\ProcessPaymentWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Receives a provider's webhook (api-specification.md §4): verify the signature over the raw body, store the event once, answer fast and
 * process on the payments queue. A rejected delivery is recorded without its content.
 */
final class WebhookIntake
{
    public function __construct(private readonly PaymentGatewayInterface $gateway, private readonly RecordsSecurityEvents $security) {}

    /** @param array<string, string> $headers */
    public function receive(string $provider, string $rawBody, array $headers): void
    {
        abort_unless($provider === $this->gateway->key() && $provider !== 'none', 404);
        try {
            $event = $this->gateway->handleWebhook($rawBody, $headers);
        } catch (InvalidWebhookSignature $e) {
            $this->store($provider, null, null, false, ['sha256' => hash('sha256', $rawBody), 'bytes' => strlen($rawBody)]);
            $this->security->record(SecurityEventType::PaymentWebhookRejected, null, ['provider' => $provider]);
            Log::warning('Payment webhook rejected', ['metric' => 'WEBHOOK_FAILURES', 'provider' => $provider]);
            throw $e;
        }

        // Only identifiers are kept: provider bodies can carry names, contacts and card details, and these rows cannot be purged.
        $this->store($provider, $event->eventId, $event->type, true,
            ['id' => $event->eventId, 'type' => $event->type, 'payment_id' => $event->providerPaymentId, 'reference' => $event->reference],
            $this->paymentId($provider, $event));

        // A repeated delivery is stored once; if the first was never processed (a lost job), this one starts it again.
        $pending = DB::table('payment_webhooks')->where('provider', $provider)->where('provider_event_id', $event->eventId)->where('signature_valid', true)
            ->whereIn('processing_status', ['RECEIVED', 'FAILED'])->value('id');
        if (is_string($pending)) {
            ProcessPaymentWebhook::dispatch($pending);
        }
    }

    /** Our payment, by the provider's id or by the reference we gave it. An event naming neither matches nothing. */
    private function paymentId(string $provider, GatewayEvent $event): ?string
    {
        $reference = Str::isUuid($event->reference) ? $event->reference : null;
        if ($event->providerPaymentId === null && $reference === null) {
            return null;
        }
        $id = DB::table('payments')->where('provider', $provider)->where(function ($q) use ($event, $reference) {
            $q->whereRaw('false');
            if ($event->providerPaymentId !== null) {
                $q->orWhere('provider_payment_id', $event->providerPaymentId);
            }
            if ($reference !== null) {
                $q->orWhere('id', $reference);
            }
        })->value('id');

        return is_string($id) ? $id : null;
    }

    /** @param array<string, mixed> $payload */
    private function store(string $provider, ?string $eventId, ?string $type, bool $valid, array $payload, ?string $paymentId = null): void
    {
        DB::table('payment_webhooks')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'provider' => $provider, 'provider_event_id' => $eventId, 'event_type' => $type,
            'signature_valid' => $valid, 'payload' => json_encode($payload), 'received_at' => now(),
            'processing_status' => $valid ? 'RECEIVED' : 'IGNORED', 'payment_id' => $paymentId,
        ]);
    }
}
