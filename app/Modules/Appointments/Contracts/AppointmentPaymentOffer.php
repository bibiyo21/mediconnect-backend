<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Users\Models\User;

/** Answered by Payments, which owns the rules: whether to offer `pay` on an appointment. */
interface AppointmentPaymentOffer
{
    /**
     * Why POST /payments would not be accepted from this user for this appointment now; null when it would be, which is when `pay` is
     * offered. Reads only, takes no locks. One of `not_the_payer`, `online_payment_unavailable`, `not_awaiting_payment`, `hold_expired`,
     * `approval_time_passed`, `payment_under_review`.
     */
    public function blockedReason(User $user, string $appointmentId): ?string;
}
