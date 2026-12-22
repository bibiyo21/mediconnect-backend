<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\DTOs\CoverageAppointment;
use App\Modules\Users\Models\User;

/** What a coverage answer does to an HMO appointment. Every method runs inside the caller's transaction, after lock(). */
interface CoverageAppointments
{
    /** Locks the hold and then the appointment (the lock order of cancel and hold expiry). */
    public function lock(string $appointmentId): ?CoverageAppointment;

    /** Coverage confirmed: PENDING_CONFIRMATION becomes CONFIRMED and the time is booked. */
    public function confirmCovered(string $appointmentId, User $actor, string $actorType): void;

    /** Tells the patient that the appointment needs their attention. Generic text only. */
    public function coverageNeedsAttention(string $appointmentId): void;

    /**
     * The patient consented to pay: PENDING_CONFIRMATION becomes a self-pay PENDING_PAYMENT with an ordinary payment hold (CONFIRMED at
     * once when the fee is zero). Nothing is charged here.
     */
    public function switchToSelfPay(string $appointmentId, User $actor): void;

    /** Whether the user is the patient or an authorized guardian. */
    public function mayActForPatient(User $user, string $patientProfileId): bool;
}
