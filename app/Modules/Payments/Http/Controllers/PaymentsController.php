<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Http\Requests\CreatePaymentRequest;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentCheckout;
use App\Modules\Payments\Services\PaymentReader;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Self-pay payments (increment 6.2). The server sets the amount; only the gateway's own answer marks anything paid. */
final class PaymentsController
{
    public function __construct(private readonly PaymentCheckout $checkout, private readonly PaymentReader $reader) {}

    /**
     * Pay for an appointment.
     *
     * Needs an `Idempotency-Key`. For your own or your dependant's PENDING_PAYMENT appointment. The amount is the booked fee. The time is
     * held a little longer, once, while the payment is open. Send the payer to `next_action.url`, then poll the payment. Starting again
     * with the same method returns the open payment.
     */
    public function store(CreatePaymentRequest $request): JsonResponse
    {
        $payment = $this->checkout->start((string) $request->validated('payable_id'), PaymentMethod::from((string) $request->validated('method')),
            $this->user($request), $request->header('Idempotency-Key'));

        return $this->respond($payment, 201);
    }

    /** One of your payments. An unfinished payment is checked with the gateway first (not more often than every few seconds). */
    public function show(Request $request, string $id): JsonResponse
    {
        abort_unless($this->user($request)->can('payments.view'), 403);

        return $this->respond($this->reader->find($this->user($request), $id));
    }

    /** The current payment of an appointment, for polling after the redirect. 404 when no payment was started. */
    public function forAppointment(Request $request, string $id): JsonResponse
    {
        abort_unless($this->user($request)->can('payments.view'), 403);

        return $this->respond($this->reader->latestForAppointment($this->user($request), $id));
    }

    private function respond(Payment $payment, int $status = 200): JsonResponse
    {
        return ApiResponse::success(new PaymentResource($this->reader->present($payment)), status: $status);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
