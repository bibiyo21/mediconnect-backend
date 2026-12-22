<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Users\Models\User;

/** What coverage needs from an HMO appointment; an answer never changes it (owner decision 2026-12-22). Every method runs inside the caller's transaction, after lock(). */
interface CoverageAppointments
{
    /** Locks the appointment row. */
    public function lock(string $appointmentId): ?CoverageAppointment;

    /** Tells the patient that the appointment needs their attention. Generic text only. */
    public function coverageNeedsAttention(string $appointmentId): void;

    /** Coverage of a walk-in could not be confirmed. Generic text only. */
    public function walkInNeedsAttention(string $patientProfileId, string $entryId): void;

    /** Whether the user is the patient or an authorized guardian. */
    public function mayActForPatient(User $user, string $patientProfileId): bool;
}
