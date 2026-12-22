<?php

namespace App\Modules\Appointments\Contracts;

/** Hold expiry is also the end of an unpaid booking (architecture.md §8.3). Scheduling, which expires holds, calls this. */
interface UnpaidAppointments
{
    /**
     * PENDING_PAYMENT and PENDING_CONFIRMATION appointments among these become EXPIRED (history written, patient told); any other status is left alone. Must run
     * inside the caller's transaction, after the caller locked the holds (lock order: hold, appointment, slot).
     *
     * @param  list<string>  $appointmentIds
     */
    public function expire(array $appointmentIds): void;

    /** Whether the doctor has a live appointment overlapping this time (used to refuse a new hold). */
    public function overlapsLive(string $doctorProfileId, string $startsAt, string $endsAt): bool;
}
