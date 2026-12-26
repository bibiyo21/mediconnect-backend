<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\ClinicPayments;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Payments\Enums\ConfirmedVia;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The payer's view of a payment. A poll of an unfinished payment asks the gateway (at most once per stale period), so a lost webhook or
 * a client that timed out still ends in the right state. Staff, doctor and finance views come with the admin payment screens.
 */
final class PaymentReader
{
    public function __construct(
        private readonly PayableAppointments $appointments,
        private readonly PaymentSettlement $settlement,
        private readonly PaymentCheckout $checkout,
        private readonly ClinicPayments $clinicPayments,
    ) {}

    public function find(User $user, string $paymentId): Payment
    {
        $payment = Payment::query()->find($paymentId);
        abort_if($payment === null || $this->appointments->standing($user, $payment->payable_id, 'payments.view') !== 'PAYER', 404, 'Payment not found.');

        return $this->refreshed($payment);
    }

    /** The newest payment the user may pay for: their own visits and their dependants', whoever pressed "pay" (review 6W-8 m-2). */
    public function latest(User $user): Payment
    {
        $payment = Payment::query()->where('payable_type', 'APPOINTMENT')->whereIn('payable_id', $this->appointments->payerAppointmentIds($user))
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        abort_if($payment === null, 404, 'No payment has been started.');

        return $this->refreshed($payment);
    }

    public function latestForAppointment(User $user, string $appointmentId): Payment
    {
        $standing = $this->appointments->standing($user, $appointmentId, 'payments.view');
        abort_if($standing === null, 404, 'Appointment not found.');
        abort_if($standing !== 'PAYER', 403, 'Only the patient or their guardian can see this payment.');
        // The payment that counts: captured money that stays, then money Finance is holding, then an open payment, then money that is
        // going or has gone back; otherwise the newest try (review 6P-3 m-1).
        $returned = "EXISTS (SELECT 1 FROM refunds WHERE refunds.payment_id = payments.id AND refunds.reason_code NOT IN ('".implode("', '", Refund::BOOKING_ENDED_REASONS)."'))";
        $payment = Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)
            ->orderByRaw('CASE WHEN paid_at IS NOT NULL AND NOT '.$returned.' THEN 0 WHEN '.Payment::HELD_FOR_FINANCE_SQL." THEN 1
                WHEN status IN ('INITIATED', 'PENDING', 'AUTHORIZED') THEN 2 WHEN paid_at IS NOT NULL THEN 3 ELSE 4 END, ".$returned.', created_at DESC, id DESC')->first();
        abort_if($payment === null, 404, 'No payment has been started for this appointment.');

        return $this->refreshed($payment);
    }

    /**
     * An open payment the payer asked to cancel hands out no link (review 6P-4 m-1): paying it would only send the money back. Asking for
     * the payment again (`POST /payments`) clears the mark and gives the link again.
     *
     * @return array{payment: Payment, appointment_status: string, cancel_requested: bool, next_action: \stdClass|null, refund: Refund|null, can_start_payment: bool, due_at_clinic: int|null, expiry_reason: 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'|null} */
    public function present(User $user, Payment $payment): array
    {
        $open = in_array($payment->status->value, PaymentStatus::open(), true);
        $cancelRequested = $open && $payment->givenUpByPayer();
        $booking = $this->appointments->paymentFacts($payment->payable_id);
        $attempt = $open && ! $cancelRequested && $payment->expires_at->gt(CarbonImmutable::now())
            ? DB::table('payment_attempts')->where('payment_id', $payment->id)->orderByDesc('attempt_no')->first(['next_action_type', 'next_action_url'])
            : null;
        // Paying now would only end the booking and send the money back: the clinic can no longer be given its hour (review book9 B-5).
        $nextAction = $attempt !== null && $this->appointments->approvalTimeGone($payment->payable_id) ? null : $attempt;

        return [
            'payment' => $payment,
            'appointment_status' => $booking['status'],
            'expiry_reason' => $booking['expiry_reason'],
            'cancel_requested' => $cancelRequested,
            'due_at_clinic' => $this->stillDue($payment->payable_id, $booking['status'], $booking['due_at_clinic']),
            'next_action' => $nextAction,
            'refund' => Refund::query()->where('payment_id', $payment->id)->latest('id')->first(),
            'can_start_payment' => $this->checkout->offered($user, $payment->payable_id)
                && ! Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $payment->payable_id)->whereIn('status', PaymentStatus::open())->exists(),
        ];
    }

    /** Less what the clinic has recorded at its desk, which it can only do once the visit is completed. */
    private function stillDue(string $appointmentId, string $status, ?int $due): ?int
    {
        return $due === null || $due === 0 || $status !== 'COMPLETED' ? $due : max(0, $due - array_sum($this->clinicPayments->desk([$appointmentId])[$appointmentId] ?? []));
    }

    private function refreshed(Payment $payment): Payment
    {
        $stale = CarbonImmutable::now()->subSeconds((int) config('payments.verify_stale_seconds'));
        if (! in_array($payment->status->value, PaymentStatus::open(), true) || $payment->provider_payment_id === null
            || ($payment->last_verified_at !== null && $payment->last_verified_at->gt($stale))
            || ! Cache::add('payment:verify:'.$payment->id, 1, (int) config('payments.verify_stale_seconds'))) {
            return $payment;
        }
        try {
            $this->settlement->sync($payment->id, ConfirmedVia::ServerVerify);
        } catch (Throwable $e) {
            report($e); // the stored state is still the truth we have; reconciliation will try again
        }

        return $payment->refresh();
    }
}
