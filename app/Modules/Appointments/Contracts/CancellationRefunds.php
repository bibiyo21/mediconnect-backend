<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\Enums\RefundEligibility;

/** What a cancellation asks of the money side (implemented by Payments). It never moves money: it opens a request for staff to decide. */
interface CancellationRefunds
{
    /**
     * Inside the cancel transaction, with the appointment locked. At most one request per booking; none for NONE, for PARTIAL (no amount
     * rule yet) or when nothing was captured.
     */
    public function request(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?string $requestedBy, bool $system = false): void;

    /** Opens the requests of cancellations recorded before requests existed. Safe to repeat. Returns how many it opened. */
    public function openMissing(): int;
}
