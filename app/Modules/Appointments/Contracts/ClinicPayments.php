<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Users\Models\User;

/** What an appointment shows about money paid at the clinic. Answered by Payments, which owns the records. Reads only, takes no locks. */
interface ClinicPayments
{
    /** @return array{amount_collected: int, currency: string, recorded_at: string}|null the live (not voided) record */
    public function recorded(string $appointmentId): ?array;

    /** True when POST /appointments/{id}/clinic-payment would be accepted from this user now. */
    public function mayRecord(User $user, string $appointmentId): bool;
}
