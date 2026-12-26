<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Users\Models\User;

/** What an appointment shows about money paid at the clinic. Answered by Payments, which owns the records. Reads only, takes no locks. */
interface ClinicPayments
{
    /**
     * The live (not voided) records of a visit, null when there is none: what was collected in all, when last, and each record, oldest
     * first. An HMO visit has one; a self-pay visit can have several part-payments.
     *
     * @return array{amount_collected: int, currency: string, recorded_at: string, entries: list<array{id: string, amount_collected: int, method: string|null, reference: string|null, recorded_at: string}>}|null
     */
    public function recorded(string $appointmentId): ?array;

    /**
     * What has been recorded as paid at the clinic for these self-pay visits, in minor units, by appointment id; one query. A visit with
     * nothing recorded is left out.
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, int>
     */
    public function collected(array $appointmentIds): array;

    /** True when POST /appointments/{id}/clinic-payment would be accepted from this user now. */
    public function mayRecord(User $user, string $appointmentId): bool;
}
