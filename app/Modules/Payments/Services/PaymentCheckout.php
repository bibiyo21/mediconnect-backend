<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\AppointmentPaymentOffer;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Exceptions\PaymentNotAllowed;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;
use App\Modules\Payments\Jobs\VerifyPayment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Starts the payment of a PENDING_PAYMENT appointment. The amount is what the server stored at booking: the fee, or the reservation fee
 * alone when the accepted terms say so. The payment row is committed before the gateway is called, with its id as the gateway reference, so a timeout or crash can be retried without a second charge.
 */
final class PaymentCheckout implements AppointmentPaymentOffer
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PayableAppointments $appointments,
        private readonly RecordsAudit $audit,
        private readonly PaymentSettlement $settlement,
    ) {}

    /** @param 'APP'|'WEB' $client which configured return address the provider sends the payer to */
    public function start(string $appointmentId, PaymentMethod $method, User $actor, ?string $idempotencyKey, string $client = 'APP'): Payment
    {
        $standing = $this->standing($actor, $appointmentId);
        abort_if($standing === null, 404, 'Appointment not found.');
        abort_if($standing !== 'PAYER', 403, 'Only the patient or their guardian can pay for this appointment.');
        $this->gateway->assertAvailable();
        $this->assertReturnAddresses();

        try {
            $payment = LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->open($appointmentId, $method, $actor, $idempotencyKey));
            if ($payment->provider_payment_id === null) {
                $this->sendToGateway($payment, $client);
            }
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }

        // Money set aside while the provider was answering: the link is not handed out. Reconciliation closes the payment (review 6P-2 n-6).
        if (Payment::underReview($appointmentId)) {
            throw $this->underReview();
        }

        return $payment->refresh();
    }

    private function underReview(): PaymentNotAllowed
    {
        return new PaymentNotAllowed('payment_under_review', 'A payment for this booking is being checked by our finance team. Please do not pay again.');
    }

    /**
     * The payer gives up an open payment, for example to use another method. It is CANCELLED only when the gateway says it can no longer
     * be paid; money that was already taken is settled instead.
     */
    public function cancel(string $paymentId, User $actor): Payment
    {
        $payment = Payment::query()->find($paymentId);
        abort_if($payment === null || $this->standing($actor, $payment->payable_id) !== 'PAYER', 404, 'Payment not found.');

        if (in_array($payment->status->value, PaymentStatus::open(), true)) {
            $this->gateway->assertAvailable();
            if ($payment->provider !== $this->gateway->key()) {
                throw new PaymentsUnavailable;
            }
            $this->audit->record('payments.cancel_requested', 'payment', $payment->id, ['appointment_id' => $payment->payable_id]);
            // Stored before the provider is asked (D-10c): its answer may be lost, and later money must still be known as given up.
            // The settlement clears it again when the provider refuses.
            $marked = Payment::query()->whereKey($payment->id)->whereIn('status', PaymentStatus::open())->whereNull('payer_cancel_requested_at')
                ->update(['payer_cancel_requested_at' => now()]) === 1;
            try {
                $this->settlement->cancel($payment->id, ConfirmedVia::ServerVerify, $marked);
            } catch (Throwable $e) {
                // Check at once what the provider did with it, instead of waiting for reconciliation.
                rescue(function () use ($payment) {
                    VerifyPayment::dispatch($payment->id, ConfirmedVia::ServerVerify);
                });
                throw $e;
            }
        } else {
            $this->rememberCancelOfClosed($payment);
        }
        $payment->refresh();
        if (Payment::query()->whereKey($payment->id)->heldForFinance()->exists()) {
            throw new PaymentNotAllowed('payment_under_review', 'This payment is being checked by our finance team.');
        }
        if ($payment->status->isCaptured()) {
            throw new PaymentNotAllowed('payment_already_paid', 'This payment was already made, so it cannot be cancelled.');
        }
        if (in_array($payment->status->value, PaymentStatus::open(), true)) {
            throw new PaymentNotAllowed('payment_not_cancellable', 'The payment provider could not cancel this payment yet. Check its status and try again.');
        }

        return $payment;
    }

    /** A payment that closed unpaid just before the payer pressed cancel is given up too: money that still arrives goes back (D-10c). */
    private function rememberCancelOfClosed(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $marked = Payment::query()->whereKey($payment->id)
                ->whereIn('status', [PaymentStatus::Failed, PaymentStatus::Expired, PaymentStatus::Cancelled])
                ->whereNull('failure_code')->whereNull('payer_cancel_requested_at')->update(['payer_cancel_requested_at' => now()]);
            if ($marked === 1) {
                $this->audit->record('payments.cancel_requested', 'payment', $payment->id, ['appointment_id' => $payment->payable_id]);
            }
        });
    }

    /** An open payment of another method does not count: paying again with its own method is still accepted. */
    public function offered(User $user, string $appointmentId): bool
    {
        return $this->blockedReason($user, $appointmentId) === null;
    }

    public function blockedReason(User $user, string $appointmentId): ?string
    {
        if ($this->standing($user, $appointmentId) !== 'PAYER') {
            return 'not_the_payer';
        }
        try {
            $this->gateway->assertAvailable();
            $this->assertReturnAddresses();
        } catch (PaymentsUnavailable) {
            return 'online_payment_unavailable';
        }
        $appointment = $this->appointments->find($appointmentId);
        if ($appointment === null) {
            return 'not_awaiting_payment';
        }

        return $this->hiddenByReview($appointment) ? 'payment_under_review' : $this->refusal($appointment)?->reasonCode();
    }

    /**
     * Money Finance is checking is said before any other reason for a booking that waits for payment: the other texts say to book again
     * (review book13b B-2).
     */
    private function hiddenByReview(PayableAppointment $appointment): bool
    {
        return $appointment->status === AppointmentStatus::PendingPayment && Payment::underReview($appointment->id);
    }

    /** @return 'PAYER'|'OTHER'|null */
    private function standing(User $user, string $appointmentId): ?string
    {
        return $this->appointments->standing($user, $appointmentId, 'appointments.create');
    }

    /** Why this appointment cannot be paid now. */
    private function refusal(PayableAppointment $appointment): ?PaymentNotAllowed
    {
        if ($appointment->status !== AppointmentStatus::PendingPayment || $appointment->feeAmount <= 0) {
            return new PaymentNotAllowed('not_awaiting_payment', 'This appointment is not waiting for a payment.');
        }
        if ($appointment->holdExpiresAt === null || $appointment->holdExpiresAt->lte(CarbonImmutable::now())) {
            return new PaymentNotAllowed('hold_expired', 'The time held for you has ended. Please book again.');
        }
        if ($this->appointments->approvalTimeGone($appointment->id)) {
            return new PaymentNotAllowed('approval_time_passed', 'This time is too close for the clinic to approve it. Please book a later time.');
        }

        return null;
    }

    /**
     * Outside a developer's machine the payer must come back to a fixed HTTPS address (D-05). A missing setting stops the payment
     * instead of sending people to the local default.
     */
    private function assertReturnAddresses(): void
    {
        if (app()->environment('local', 'testing')) {
            return;
        }
        foreach (['APP', 'WEB'] as $client) {
            $url = (string) config("payments.return_urls.{$client}");
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || in_array(parse_url($url, PHP_URL_HOST), [null, false, 'localhost', '127.0.0.1'], true)) {
                Log::critical('A payment return address is missing or is not HTTPS', ['metric' => 'PAYMENT_FAILURES', 'client' => $client]);
                throw new PaymentsUnavailable;
            }
        }
    }

    private function open(string $appointmentId, PaymentMethod $method, User $actor, ?string $idempotencyKey): Payment
    {
        $appointment = $this->appointments->lock($appointmentId);
        abort_if($appointment === null, 404, 'Appointment not found.');
        // Before the open payment is handed out again: nothing may be paid on top of money Finance is checking.
        if ($this->hiddenByReview($appointment)) {
            throw $this->underReview();
        }
        $refusal = $this->refusal($appointment);
        if ($refusal !== null) {
            throw $refusal;
        }
        $open = Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)->whereIn('status', PaymentStatus::open())->lockForUpdate()->first();
        if ($open !== null) {
            if ($open->method !== $method->value) {
                throw new PaymentNotAllowed('payment_in_progress', 'A payment with another method is already in progress.');
            }
            // Going on with it takes back an earlier cancel of it (D-10c).
            if ($open->payer_cancel_requested_at !== null) {
                $open->forceFill(['payer_cancel_requested_at' => null])->save();
                $this->audit->record('payments.cancel_withdrawn', 'payment', $open->id, ['appointment_id' => $appointmentId]);
            }

            return $open;
        }
        $expires = $this->appointments->extendHoldForPayment($appointmentId)
            ?? throw new PaymentNotAllowed('hold_expired', 'The time held for you has ended. Please book again.');

        $payment = new Payment;
        $payment->forceFill([
            'payable_type' => 'APPOINTMENT', 'payable_id' => $appointmentId, 'payer_user_id' => $actor->id, 'provider' => $this->gateway->key(),
            'method' => $method->value, 'amount' => $appointment->onlineDue, 'currency' => $appointment->currency, 'refunded_amount' => 0,
            'status' => PaymentStatus::Initiated, 'expires_at' => $expires, 'idempotency_key' => $idempotencyKey, 'version' => 1,
        ])->save();
        $this->audit->record('payments.initiated', 'payment', $payment->id, ['appointment_id' => $appointmentId, 'method' => $method->value, 'amount' => $payment->amount, 'currency' => $payment->currency]);

        return $payment;
    }

    private function sendToGateway(Payment $payment, string $client): void
    {
        $checkout = $this->gateway->createPayment(new PaymentOrder($payment->id, $payment->amount, $payment->currency, PaymentMethod::from($payment->method), $payment->expires_at,
            (string) config("payments.return_urls.{$client}") ?: null));

        DB::transaction(function () use ($payment, $checkout) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PaymentStatus::Initiated) {
                $locked->forceFill(['status' => PaymentStatus::Pending, 'version' => $locked->version + 1]);
            }
            // A webhook may already have moved it; only the missing id is filled in then.
            $locked->forceFill(['provider_payment_id' => $locked->provider_payment_id ?? $checkout->providerPaymentId])->save();
            DB::table('payment_attempts')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'payment_id' => $locked->id, 'attempt_no' => 1, 'method' => $locked->method,
                'provider_attempt_id' => $checkout->providerPaymentId, 'status' => 'PENDING',
                'next_action_type' => $checkout->nextActionType, 'next_action_url' => $checkout->nextActionUrl, 'created_at' => now(),
            ]);
        });
    }
}
