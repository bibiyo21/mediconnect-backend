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
     * What counts against the desk balance of these self-pay visits, in minor units, by appointment id; one query. `collected` is what was
     * recorded as paid, `discounted` the lawful discount; each null where there is none, and a visit with neither is left out.
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, array{collected: int|null, discounted: int|null}>
     */
    public function desk(array $appointmentIds): array;

    /**
     * The live lawful discount of a visit, null when there is none.
     *
     * @return array{id: string, kind: string, amount: int, currency: string, recorded_at: string}|null
     */
    public function lawfulDiscount(string $appointmentId): ?array;

    /**
     * The desk records this user may add to the visit now: what POST /appointments/{id}/clinic-payment and /lawful-discount would accept.
     *
     * @return list<'record_clinic_payment'|'record_lawful_discount'>
     */
    public function deskActions(User $user, string $appointmentId): array;
}
