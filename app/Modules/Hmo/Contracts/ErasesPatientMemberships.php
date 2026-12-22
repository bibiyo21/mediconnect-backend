<?php

namespace App\Modules\Hmo\Contracts;

/** Account deletion (D-38): retires a patient profile's memberships and overwrites their number and member name. Rows are kept. */
interface ErasesPatientMemberships
{
    public function erasePatientMemberships(string $patientProfileId): void;
}
