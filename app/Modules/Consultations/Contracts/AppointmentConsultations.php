<?php

namespace App\Modules\Consultations\Contracts;

use App\Modules\Consultations\DTOs\AppointmentVisit;

/**
 * The consultation of an online appointment (increment 8-2). Every method runs inside the caller's transaction, with the appointment row
 * locked, and does nothing for an in-person appointment.
 */
interface AppointmentConsultations
{
    /** The appointment is CONFIRMED: opens its SCHEDULED consultation and room record. Safe to repeat. */
    public function confirmed(AppointmentVisit $visit): void;

    /** The appointment moved to another time: the room's opening and closing times follow. */
    public function moved(AppointmentVisit $visit): void;

    /** The appointment was cancelled, expired or recorded as a no-show: the consultation is CANCELLED and the room ENDED. Safe to repeat. */
    public function closed(string $appointmentId): void;

    /** Whether the appointment has a consultation that is not COMPLETED, so only ending it may complete the appointment. */
    public function awaitsEnd(string $appointmentId): bool;
}
