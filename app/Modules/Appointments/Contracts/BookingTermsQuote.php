<?php

namespace App\Modules\Appointments\Contracts;

use App\Modules\Appointments\DTOs\BookingTerms;

/** What a booking with these rules would cost. Pure arithmetic: nothing is read or stored. */
interface BookingTermsQuote
{
    /**
     * @param  array{pay_at_clinic?: bool|null, reservation_fee_type?: string|null, reservation_fee_amount?: int|null,
     *     reservation_fee_basis_points?: int|null, reservation_fee_deductible?: bool|null, followup_rule?: string|null,
     *     followup_basis_points?: int|null}  $rules
     */
    public function calculate(int $consultationFee, bool $hmo, array $rules, bool $followUpEligible = false): BookingTerms;
}
