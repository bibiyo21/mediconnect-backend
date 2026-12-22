<?php

namespace App\Modules\Hmo\Contracts;

use App\Modules\Hmo\DTOs\CoverageRequest;
use App\Modules\Hmo\Exceptions\HmoRefused;
use Illuminate\Database\Query\Builder;

/** What booking and walk-in registration need from HMO coverage. Every method runs inside the caller's transaction. */
interface CoverageChecks
{
    /**
     * Locks the patient's membership FOR SHARE and checks it can be used for this visit: not retired, a listed organization, valid on the
     * date, accepted by the doctor at this location and the location accredited. For a NEW visit only: an organization the regulator's register
     * no longer lists is refused (`hmo_not_on_register`). This promises nothing about coverage.
     *
     * @throws HmoRefused
     */
    public function prepare(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest;

    /** The same checks for a visit that is already booked, when the clinic confirms coverage: the register is not asked again. */
    public function recheck(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest;

    /**
     * A visit that moves is never refused over its HMO (owner, 2026-12-22): the card is locked and described, and when it does not hold on the
     * new date the clinic finds that out at its next answer. Call {@see self::lockForMove()} first, then {@see self::reopen()}.
     */
    public function prepareForMove(string $membershipId, string $patientProfileId, string $doctorId, string $locationId, string $consultationType, string $date): CoverageRequest;

    /** A PENDING check for exactly one appointment or walk-in entry. Returns its id. */
    public function open(CoverageRequest $request, ?string $appointmentId, ?string $walkinEntryId, string $doctorId, string $locationId): string;

    /**
     * First step of moving an HMO visit: locks its check before the card (the lock order of an answer and of an erasure). True when the
     * patient has consented to pay, so the move needs no HMO check.
     */
    public function lockForMove(string $appointmentId): bool;

    /**
     * The visit moved: the same check asks again, without the earlier answer, LOA reference, notes or consent.
     */
    public function reopen(CoverageRequest $request, string $appointmentId): void;

    /** A query of the appointments whose coverage was rejected or unavailable: `appointment_id` and `consented` (to pay). No membership data. */
    public function failedAppointmentChecks(): Builder;

    /**
     * @param  list<string>  $entryIds
     * @return array<string, array{status: string, hmo_name: string|null}> keyed by walk-in entry id. No membership data.
     */
    public function walkInSummaries(array $entryIds): array;

    /** The appointment ended without an answer: an unanswered check becomes EXPIRED. An answered one keeps its answer. */
    public function close(string $appointmentId): void;

    /**
     * What anyone who may read the appointment is told. No membership data.
     *
     * @return array{id: string, status: string, loa_required: bool|null, checked_at: string|null, self_pay_consented: bool, blocking_reason: array{code: string, message: string}|null}|null
     */
    public function summary(string $appointmentId): ?array;

    /**
     * Why each unanswered check of a live visit could not be confirmed today, read without locks: for showing only, never to decide a write.
     *
     * @param  list<string>  $checkIds
     * @return array<string, array{code: string, message: string}> keyed by check id; absent when nothing blocks it
     */
    public function blockingReasons(array $checkIds): array;
}
