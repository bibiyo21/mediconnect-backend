<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\DTOs\CancellationFacts;
use App\Modules\Appointments\DTOs\ClinicVisit;
use App\Modules\Appointments\DTOs\ClinicVisitRow;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\PaidOutcome;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * What Payments needs from Appointments (increment 6.2). Appointment state stays owned here. lock(), extendHoldForPayment() and
 * confirmPaid() must run inside the caller's transaction; the lock order is hold, appointment, then the caller's payment row, then slot.
 */
interface PayableAppointments
{
    /** Locks the appointment's holds, then the appointment. */
    public function lock(string $appointmentId): ?PayableAppointment;

    /** The same facts as lock(), without locking: for reads only, never to decide a write. */
    public function find(string $appointmentId): ?PayableAppointment;

    /** The facts of a visit paid at the clinic (7C). Call lock() first when the answer decides a write. */
    public function clinicVisit(string $appointmentId): ?ClinicVisit;

    /** True when the user has some standing at the appointment: may read it, or is a member of its location. */
    public function knows(User $user, string $appointmentId): bool;

    /** The one extension of D-10 for a payment that is going to the gateway. Returns the hold's expiry, or null when it has ended. */
    public function extendHoldForPayment(string $appointmentId): ?CarbonImmutable;

    /** Applies a payment the gateway confirmed: confirm the booking, or say why the money cannot be used. */
    public function confirmPaid(string $appointmentId): PaidOutcome;

    /**
     * The booking waits for a payment at a clinic that approves by hand, and the time left no longer gives the clinic its open hour to
     * answer (HAG-169): money paid now would only be returned.
     */
    public function approvalTimeGone(string $appointmentId): bool;

    /**
     * What a payment read says about its booking, in one query. `due_at_clinic` (centavos) only for a booking with accepted terms that pays
     * online: 0 where all of it is paid online or the visit will not take place, and null where staff waived the fee. `expiry_reason` only
     * for one that expired because the clinic did not answer, or because the payment came too late for it to answer.
     *
     * @return array{status: string, due_at_clinic: int|null, expiry_reason: 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'|null}
     */
    public function paymentFacts(string $appointmentId): array;

    /** The current status, without locking. */
    public function status(string $appointmentId): ?AppointmentStatus;

    /** @return 'PAYER'|'OTHER'|null PAYER: the patient or an authorized guardian; OTHER: may see the appointment; null: no standing */
    public function standing(User $user, string $appointmentId, string $permission): ?string;

    /** A query of the ids of the appointments whose patient the user is, or is an authorized guardian of. */
    public function payerAppointmentIds(User $user): Builder;

    /** @return list<string> accounts to tell about the patient's payment */
    public function patientUserIds(string $appointmentId): array;

    /** Whether the user is the appointment's doctor or a member of the clinic location it is at. */
    public function isProvider(User $user, string $appointmentId): bool;

    /** Who made the booking, whether or not they still act for the patient; null for no such appointment. */
    public function bookedBy(string $appointmentId): ?string;

    /**
     * The appointments of these where the user has a part: the patient or their guardian (`patientUserIds()`), or the provider
     * (`isProvider()`), or whoever made the booking (`bookedBy()`). The same answer as those three, in a few queries for a whole page: for lists only, a decision asks one at a time.
     *
     * @param  list<string>  $appointmentIds
     * @return list<string>
     */
    public function involving(User $user, array $appointmentIds): array;

    /**
     * @param  list<string>  $appointmentIds
     * @return array<string, CancellationFacts> by appointment id, cancelled appointments only
     */
    public function cancellationFacts(array $appointmentIds): array;

    /**
     * The reservation fee that was waived on these bookings, whoever waived it (review book12 N-6).
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, array{source: string, reason_code: string, amount_waived: int}> by appointment id
     */
    public function feeWaivers(array $appointmentIds): array;

    /**
     * @param  list<string>  $appointmentIds
     * @return array<string, ClinicVisitRow> keyed by appointment id
     */
    public function visitRows(array $appointmentIds): array;

    /**
     * HMO visits the patient would pay at the clinic that have no record yet, oldest first: completed (agreed or not), or agreed to and
     * past their time without being closed. Cancelled and no-show visits are left out.
     *
     * @param  Builder  $recordedIds  a query of the appointment ids that already have a live record
     * @param  list<string>|null  $locationIds  null for every location
     * @return LengthAwarePaginator<int, ClinicVisitRow>
     */
    public function unrecordedClinicVisits(Builder $recordedIds, ?array $locationIds, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator;

    /**
     * Completed self-pay visits with accepted terms that still have money to be collected at the clinic, oldest first. Empty while the
     * clinics' booking settings are off.
     *
     * @param  Builder  $collected  a query of (`appointment_id`, `collected`): what has been recorded per visit
     * @param  list<string>|null  $locationIds  null for every location
     * @return LengthAwarePaginator<int, ClinicVisitRow>
     */
    public function unpaidDeskVisits(Builder $collected, ?array $locationIds, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator;
}
