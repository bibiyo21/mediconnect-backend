<?php

namespace App\Modules\Hmo\Contracts;

use App\Modules\Hmo\DTOs\CoverageRequest;
use App\Modules\Hmo\Exceptions\HmoRefused;
use Carbon\CarbonImmutable;

/** What booking and walk-in registration need from HMO coverage. Every method runs inside the caller's transaction. */
interface CoverageChecks
{
    /**
     * Locks the patient's membership FOR SHARE and checks it can be used for this visit: not retired, a listed organization, valid on the
     * date, accepted by the doctor at this location and the location accredited. This promises nothing about coverage.
     *
     * @throws HmoRefused
     */
    public function prepare(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest;

    /** A PENDING check for exactly one appointment or walk-in entry. Returns its id. */
    public function open(CoverageRequest $request, ?string $appointmentId, ?string $walkinEntryId, string $doctorId, string $locationId, ?CarbonImmutable $expiresAt): string;

    /** The appointment ended without an answer: an unanswered check becomes EXPIRED. An answered one keeps its answer. */
    public function close(string $appointmentId): void;

    /**
     * What anyone who may read the appointment is told. No membership data.
     *
     * @return array{id: string, status: string, loa_required: bool|null, checked_at: string|null, decide_by: string|null}|null
     */
    public function summary(string $appointmentId): ?array;
}
