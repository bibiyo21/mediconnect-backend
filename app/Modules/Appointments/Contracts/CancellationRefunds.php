<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\Enums\RefundEligibility;

/** What the end of a booking asks of the money side (implemented by Payments). It never moves money in the caller's transaction. */
interface CancellationRefunds
{
    /**
     * Inside the cancel transaction, with the appointment locked. At most one request per booking; none for NONE or when nothing was
     * captured. FULL asks for the captured amount; PARTIAL for all of it but $kept, or, where the booking has no refund terms, for
     * $providerPercent of it, rounded down to the minor unit.
     *
     * @param  int|null  $providerPercent  doctor_cancel_refund_percent of the booking's own policy snapshot; null when it carries none
     * @param  int|null  $kept  the centavos the accepted refund terms keep (increment 10); null where the booking has none
     */
    public function request(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?string $requestedBy, ?int $providerPercent, bool $system = false, ?int $kept = null): void;

    /**
     * Inside the transaction that records a missed visit, with the appointment locked: one request for the captured money less $kept, or
     * none when nothing goes back.
     */
    public function requestForNoShow(string $appointmentId, RefundEligibility $eligibility, string $requestedBy, int $kept): void;

    /**
     * The amount request() would ask for if the booking were cancelled now; null when it would open no request. Writes and locks nothing.
     *
     * @return array{amount: int, currency: string}|null
     */
    public function wouldRequest(string $appointmentId, RefundEligibility $eligibility, bool $patientSide, ?int $providerPercent, ?int $kept = null): ?array;

    /**
     * Inside the transaction that ends a booking which waited for the clinic's approval, with the appointment locked: all of its captured
     * money goes back without anyone deciding it, at most once. Nothing when nothing was captured.
     */
    public function returnUnapproved(string $appointmentId): void;

    /** Inside the cancel transaction: a payment still open for the cancelled booking is closed at the gateway after commit. */
    public function closeOpenPayments(string $appointmentId): void;

    /** Opens the requests of cancellations recorded before requests existed. Safe to repeat. Returns how many it opened. */
    public function openMissing(): int;
}
