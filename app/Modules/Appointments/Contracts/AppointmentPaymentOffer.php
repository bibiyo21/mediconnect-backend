<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Users\Models\User;

/** Answered by Payments, which owns the rules: whether to offer `pay` on an appointment. */
interface AppointmentPaymentOffer
{
    /** True when POST /payments would be accepted from this user for this appointment now. Reads only, takes no locks. */
    public function offered(User $user, string $appointmentId): bool;
}
