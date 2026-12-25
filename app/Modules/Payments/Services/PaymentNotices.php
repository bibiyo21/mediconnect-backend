<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Payments\Models\Payment;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;

/** In-app notices only, with generic text and identifiers (§18.3). */
final class PaymentNotices
{
    public function __construct(private readonly SendsNotifications $notifications, private readonly PayableAppointments $appointments) {}

    public function failed(Payment $payment): void
    {
        $this->send($payment, 'payments.failed', 'Payment not completed', 'Your payment was not completed. You can try again while your time is held.');
    }

    public function returning(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_started', 'Your payment will be returned', 'Your payment arrived but the booking could not be confirmed. The full amount will be refunded.');
    }

    public function returningUnapproved(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_started', 'Your payment will be returned', 'Your booking ended before the clinic approved it. The full amount you paid will be refunded.');
    }

    public function returningCancelled(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_started', 'Your payment will be returned', 'A payment you had cancelled still arrived. The full amount will be refunded.');
    }

    /** A second payment, or one of the wrong amount: Finance decides, so no outcome is promised. */
    public function underReview(Payment $payment): void
    {
        $this->send($payment, 'payments.under_review', 'Your payment is being checked', 'We received a payment that needs checking. Please do not pay again. Open the app for your booking.');
    }

    /** D-10e: Finance closed an entry for which no money was received. */
    public function checked(Payment $payment): void
    {
        $this->send($payment, 'payments.check_completed', 'Your payment check is complete', 'We finished checking your payment. Open the app for your booking.');
    }

    public function refunded(Payment $payment): void
    {
        $this->send($payment, 'payments.refunded', 'Refund processed', 'Your refund was processed. It can take a few days to appear.');
    }

    public function refundApproved(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_approved', 'Refund approved', 'Your refund was approved and is being sent to the payment provider. Check your booking for its status.');
    }

    public function refundRejected(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_rejected', 'Refund not approved', 'Your refund request was not approved. Please contact support if you have questions.');
    }

    public function refundFailed(Payment $payment): void
    {
        $this->send($payment, 'payments.refund_failed', 'Refund not sent', 'We could not send your refund. Please contact support.');
    }

    /** A clinic recorded or Finance voided a payment at the desk (7C). No amount or reason: the app shows them. */
    public function visitUpdated(string $appointmentId): void
    {
        foreach ($this->appointments->patientUserIds($appointmentId) as $userId) {
            $this->notifications->notify($userId, 'appointments.visit_updated', 'Your visit was updated', 'Your visit was updated. Open MediConnect to see it.', ['appointment_id' => $appointmentId], false);
        }
    }

    /** To everyone who can decide refunds: no amount, name or reason, the list shows them. */
    public function needsReview(string $refundId): void
    {
        foreach (User::query()->permission('refunds.approve')->where('status', UserStatus::Active)->pluck('id') as $userId) {
            $this->notifications->notify((string) $userId, 'payments.refund_review', 'A refund needs review', 'Open the refunds that need review.', ['refund_id' => $refundId], false);
        }
    }

    private function send(Payment $payment, string $type, string $title, string $body): void
    {
        foreach ($this->appointments->patientUserIds($payment->payable_id) as $userId) {
            $this->notifications->notify($userId, $type, $title, $body, ['appointment_id' => $payment->payable_id, 'payment_id' => $payment->id], false);
        }
    }
}
