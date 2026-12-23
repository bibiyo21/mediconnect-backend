<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\DTOs\VisitState;
use App\Modules\Users\Models\User;

/**
 * How a consultation moves its appointment (increment 8-2). `lock` comes first, inside the caller's transaction; the moves then change the
 * status through the state machine, once each. `completed` is what starts the doctor's payout wait.
 */
interface ConsultationVisits
{
    /** Locks the appointment (its active hold first, the order of every appointment path) and returns where it stands. */
    public function lock(string $appointmentId): VisitState;

    /** CONFIRMED, CHECKED_IN or INTERRUPTED to IN_PROGRESS. */
    public function started(string $appointmentId, User $actor): void;

    /** IN_PROGRESS to INTERRUPTED. */
    public function interrupted(string $appointmentId, User $actor): void;

    /** IN_PROGRESS or INTERRUPTED to COMPLETED. */
    public function completed(string $appointmentId, User $actor): void;
}
