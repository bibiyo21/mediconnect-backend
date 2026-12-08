<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\AppointmentPaymentOffer;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Payments\Contracts\PaymentGatewayInterface;
use App\Modules\Payments\DTOs\PaymentOrder;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Payments\Exceptions\PaymentNotAllowed;
use App\Modules\Payments\Exceptions\PaymentsUnavailable;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Starts the payment of a PENDING_PAYMENT appointment. The amount is the fee the server stored at booking. The payment row is committed
 * before the gateway is called, with its id as the gateway reference, so a timeout or crash can be retried without a second charge.
 */
final class PaymentCheckout implements AppointmentPaymentOffer
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PayableAppointments $appointments,
        private readonly RecordsAudit $audit,
    ) {}

    public function start(string $appointmentId, PaymentMethod $method, User $actor, ?string $idempotencyKey): Payment
    {
        $standing = $this->standing($actor, $appointmentId);
        abort_if($standing === null, 404, 'Appointment not found.');
        abort_if($standing !== 'PAYER', 403, 'Only the patient or their guardian can pay for this appointment.');
        $this->gateway->assertAvailable();

        try {
            $payment = LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), fn () => $this->open($appointmentId, $method, $actor, $idempotencyKey));
            if ($payment->provider_payment_id === null) {
                $this->sendToGateway($payment);
            }
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }

        return $payment->refresh();
    }

    /** An open payment of another method does not count: paying again with its own method is still accepted. */
    public function offered(User $user, string $appointmentId): bool
    {
        if ($this->standing($user, $appointmentId) !== 'PAYER') {
            return false;
        }
        try {
            $this->gateway->assertAvailable();
        } catch (PaymentsUnavailable) {
            return false;
        }
        $appointment = $this->appointments->find($appointmentId);

        return $appointment !== null && $this->refusal($appointment) === null;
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

        return null;
    }

    private function open(string $appointmentId, PaymentMethod $method, User $actor, ?string $idempotencyKey): Payment
    {
        $appointment = $this->appointments->lock($appointmentId);
        abort_if($appointment === null, 404, 'Appointment not found.');
        $refusal = $this->refusal($appointment);
        if ($refusal !== null) {
            throw $refusal;
        }
        $open = Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)->whereIn('status', PaymentStatus::open())->lockForUpdate()->first();
        if ($open !== null) {
            if ($open->method !== $method->value) {
                throw new PaymentNotAllowed('payment_in_progress', 'A payment with another method is already in progress.');
            }

            return $open;
        }
        $expires = $this->appointments->extendHoldForPayment($appointmentId)
            ?? throw new PaymentNotAllowed('hold_expired', 'The time held for you has ended. Please book again.');

        $payment = new Payment;
        $payment->forceFill([
            'payable_type' => 'APPOINTMENT', 'payable_id' => $appointmentId, 'payer_user_id' => $actor->id, 'provider' => $this->gateway->key(),
            'method' => $method->value, 'amount' => $appointment->feeAmount, 'currency' => $appointment->currency, 'refunded_amount' => 0,
            'status' => PaymentStatus::Initiated, 'expires_at' => $expires, 'idempotency_key' => $idempotencyKey, 'version' => 1,
        ])->save();
        $this->audit->record('payments.initiated', 'payment', $payment->id, ['appointment_id' => $appointmentId, 'method' => $method->value, 'amount' => $payment->amount, 'currency' => $payment->currency]);

        return $payment;
    }

    private function sendToGateway(Payment $payment): void
    {
        $checkout = $this->gateway->createPayment(new PaymentOrder($payment->id, $payment->amount, $payment->currency, PaymentMethod::from($payment->method), $payment->expires_at));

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
