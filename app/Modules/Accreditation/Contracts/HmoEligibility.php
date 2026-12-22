<?php

namespace App\Modules\Accreditation\Contracts;

use App\Modules\Accreditation\DTOs\AcceptedHmo;

/** What booking and search need from acceptance and accreditation (§12.8, §12.9). Only VERIFIED rows in date of listed organizations count (D-29). */
interface HmoEligibility
{
    /**
     * Whether the doctor accepts this organization (and plan) for this kind of consultation at this location on this date.
     *
     * @return array{accepted: bool, loa_required: bool|null}
     */
    public function acceptance(string $doctorId, string $locationId, string $consultationType, string $hmoId, ?string $planId, string $date): array;

    public function accredited(string $locationId, string $hmoId, string $date): bool;

    /** @return list<AcceptedHmo> the doctor's verified acceptance rows that are in date on any day from $from to $until */
    public function acceptedBy(string $doctorId, string $from, string $until): array;

    /**
     * Doctors with a verified acceptance of this organization in date on $date, optionally only where it applies.
     *
     * @return list<string> doctor profile ids
     */
    public function doctorsAccepting(string $hmoId, string $date, ?string $consultationType = null, ?string $city = null, ?string $clinicId = null): array;

    /** @return list<string> every doctor with any acceptance row for the organization: the documents a change to it may touch */
    public function doctorsWithAcceptance(string $hmoId): array;
}
