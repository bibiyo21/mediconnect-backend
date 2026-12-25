<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Http\Requests\CancelPaymentRequest;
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
     * Needs an `Idempotency-Key`. For your own or your dependant's PENDING_PAYMENT appointment. The server sets the amount. Where the clinic approves by hand, payment sends the booking to it
     * (PENDING_CONFIRMATION); `409` with reason_code `approval_time_passed` when it no longer has the time to answer. The time is
     * held a little longer, once, while the payment is open. Send the payer to `next_action.url`, then poll the payment. Starting again
     * with the same method returns the open payment
     * and takes back an earlier cancel of it.
     */
    public function store(CreatePaymentRequest $request): JsonResponse
    {
        $payment = $this->checkout->start((string) $request->validated('payable_id'), PaymentMethod::from((string) $request->validated('method')),
            $this->user($request), $request->header('Idempotency-Key'), $request->returnClient());

        return $this->respond($request, $payment, 201);
    }

    /**
     * Cancel an open payment, for example to pay with another method.
     *
     * Needs an `Idempotency-Key`. Only the payer. The payment is CANCELLED only when the payment provider confirms it can no longer be
     * paid; it may also answer EXPIRED or FAILED, which is as final. The booking and its held time are not changed. Repeating it changes
     * nothing. Money that still arrives on a payment you cancelled is refunded in full and confirms nothing. 409 `payment_already_paid`, `payment_not_cancellable` (read the payment and try again) or `payment_under_review`.
     */
    public function cancel(CancelPaymentRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->checkout->cancel($id, $this->user($request)));
    }

    /**
     * Your newest payment, for the page the payment provider sends you back to.
     *
     * The payment started last for your visits or your dependants'. `payable_id` is the appointment and `appointment_status` its state.
     * An unfinished payment is checked with the gateway first. Coming back proves nothing: read this until it is settled. 404 when no
     * payment was ever started.
     */
    public function latest(Request $request): JsonResponse
    {
        abort_unless($this->user($request)->can('payments.view'), 403);

        return $this->respond($request, $this->reader->latest($this->user($request)));
    }

    /** One of your payments. An unfinished payment is checked with the gateway first (not more often than every few seconds). */
    public function show(Request $request, string $id): JsonResponse
    {
        abort_unless($this->user($request)->can('payments.view'), 403);

        return $this->respond($request, $this->reader->find($this->user($request), $id));
    }

    /**
     * The payment that counts for an appointment, for polling after the redirect.
     *
     * Money that was taken and stays, else money Finance is checking, else the open payment, else money that is going back, else the
     * newest try. `can_start_payment` says whether `POST /payments` can start a new one now. 404 when no payment was started.
     */
    public function forAppointment(Request $request, string $id): JsonResponse
    {
        abort_unless($this->user($request)->can('payments.view'), 403);

        return $this->respond($request, $this->reader->latestForAppointment($this->user($request), $id));
    }

    private function respond(Request $request, Payment $payment, int $status = 200): JsonResponse
    {
        return ApiResponse::success(new PaymentResource($this->reader->present($this->user($request), $payment)), status: $status);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
