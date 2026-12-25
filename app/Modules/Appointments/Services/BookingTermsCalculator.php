<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Contracts\BookingTermsQuote;
use App\Modules\Appointments\DTOs\BookingTerms;
use App\Modules\Appointments\DTOs\PaymentOption;
use App\Modules\Appointments\Enums\PaymentChoice;
use InvalidArgumentException;

/**
 * The terms of one booking (booking-fees-design.md section 5, D-47), from the rules `SchedulingPolicies::bookingRules()` resolves. Pure:
 * no database, no clock. Integer centavos and basis points only; a share is rounded down.
 *
 * A required reservation fee is always paid online. With no fee, or a waived one, the patient may also pay at the clinic, unless the clinic
 * takes money online only. A clinic with no settings gets no fee and both ways to pay (D-47 Q6).
 */
final class BookingTermsCalculator implements BookingTermsQuote
{
    private const BASIS = 10_000;

    /**
     * @param  array{pay_at_clinic?: bool|null, reservation_fee_type?: string|null, reservation_fee_amount?: int|null,
     *     reservation_fee_basis_points?: int|null, reservation_fee_deductible?: bool|null, followup_rule?: string|null,
     *     followup_basis_points?: int|null}  $rules
     * @param  bool  $followUpEligible  whether the records show this visit qualifies for the follow-up rule; decided elsewhere
     */
    public function calculate(int $consultationFee, bool $hmo, array $rules, bool $followUpEligible = false): BookingTerms
    {
        if ($consultationFee < 0) {
            throw new InvalidArgumentException('A consultation fee cannot be negative.');
        }
        // HMO visits have no reservation fee, and a visit without a price has nothing to pay.
        if ($hmo || $consultationFee === 0) {
            return new BookingTerms($consultationFee, 0, 0, true, $consultationFee, []);
        }

        $deductible = $rules['reservation_fee_deductible'] ?? true;
        $standard = match ($rules['reservation_fee_type'] ?? null) {
            'FIXED' => (int) ($rules['reservation_fee_amount'] ?? 0),
            'PERCENT' => $this->share($consultationFee, (int) ($rules['reservation_fee_basis_points'] ?? 0)),
            default => 0,
        };
        // A deductible fee is never above what it is part of.
        if ($deductible) {
            $standard = min($standard, $consultationFee);
        }
        $fee = ! $followUpEligible ? $standard : match ($rules['followup_rule'] ?? null) {
            'WAIVED' => 0,
            'REDUCED' => $this->share($standard, (int) ($rules['followup_basis_points'] ?? self::BASIS)),
            default => $standard,
        };
        $deductible = $fee === 0 || $deductible;
        $total = $consultationFee + ($deductible ? 0 : $fee);

        $atClinicAllowed = $rules['pay_at_clinic'] ?? true;
        $options = [];
        if ($atClinicAllowed && $fee === 0) {
            $options[] = new PaymentOption(PaymentChoice::Clinic, 0, $total);
        }
        // Paying the fee only leaves a balance for the desk; with none left it is the same as paying everything.
        if ($atClinicAllowed && $fee > 0 && $fee < $total) {
            $options[] = new PaymentOption(PaymentChoice::ReservationFee, $fee, $total - $fee);
        }
        $options[] = new PaymentOption(PaymentChoice::FullOnline, $total, 0);

        return new BookingTerms($consultationFee, $fee, $standard - $fee, $deductible, $total, $options);
    }

    private function share(int $amount, int $basisPoints): int
    {
        return intdiv($amount * $basisPoints, self::BASIS);
    }
}
