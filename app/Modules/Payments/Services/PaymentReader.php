<?php

namespace App\Modules\Payments\Services;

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
    public function __construct(private readonly PayableAppointments $appointments, private readonly PaymentSettlement $settlement) {}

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
        // A captured payment is the one that matters (the one not being returned first), then one Finance is still holding; otherwise the newest try.
        $payment = Payment::query()->where('payable_type', 'APPOINTMENT')->where('payable_id', $appointmentId)
            ->orderByRaw('(paid_at IS NULL), '.Payment::HELD_FOR_FINANCE_SQL.' DESC, EXISTS (SELECT 1 FROM refunds WHERE refunds.payment_id = payments.id AND refunds.reason_code NOT IN (\'PATIENT_CANCELLATION\', \'DOCTOR_CANCELLATION\')), created_at DESC, id DESC')->first();
        abort_if($payment === null, 404, 'No payment has been started for this appointment.');

        return $this->refreshed($payment);
    }

    /** @return array{payment: Payment, appointment_status: string, next_action: \stdClass|null, refund: Refund|null} */
    public function present(Payment $payment): array
    {
        $attempt = in_array($payment->status->value, PaymentStatus::open(), true) && $payment->expires_at->gt(CarbonImmutable::now())
            ? DB::table('payment_attempts')->where('payment_id', $payment->id)->orderByDesc('attempt_no')->first(['next_action_type', 'next_action_url'])
            : null;

        return [
            'payment' => $payment,
            'appointment_status' => (string) $this->appointments->status($payment->payable_id)?->value,
            'next_action' => $attempt,
            'refund' => Refund::query()->where('payment_id', $payment->id)->latest('id')->first(),
        ];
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
