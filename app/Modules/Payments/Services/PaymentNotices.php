<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Notifications\Contracts\SendsNotifications;
use App\Modules\Payments\Models\Payment;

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

    public function refunded(Payment $payment): void
    {
        $this->send($payment, 'payments.refunded', 'Refund processed', 'Your refund was processed. It can take a few days to appear.');
    }

    private function send(Payment $payment, string $type, string $title, string $body): void
    {
        foreach ($this->appointments->patientUserIds($payment->payable_id) as $userId) {
            $this->notifications->notify($userId, $type, $title, $body, ['appointment_id' => $payment->payable_id, 'payment_id' => $payment->id], false);
        }
    }
}
