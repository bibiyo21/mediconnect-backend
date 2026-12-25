<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use Carbon\CarbonImmutable;

/**
 * The only judge of a booking's terms (booking fees increment 5). The terms endpoint and the booking both ask here, so they cannot differ.
 *
 * The terms state only what a booking does today: a priced self-pay visit is paid online in full (pay at clinic and paying the reservation
 * fee alone are increments 7 and 8), confirmation is automatic (approval is increment 6), there is no follow-up waiver yet (increment 11),
 * and the only cancellation rule applied is a deadline in hours (the other rules change refunds, increment 10).
 */
final class SlotTermsResolver
{
    public function __construct(private readonly BookableSlots $slots, private readonly BookingTermsCalculator $calculator) {}

    /** The terms in force at $at, the time the slot was read at. Null while the platform switch is off: there are then no terms to accept. */
    public function for(BookableSlot $slot, bool $hmo, CarbonImmutable $at): ?SlotTerms
    {
        $policy = $this->slots->bookingPolicy($slot, $at);
        if ($policy === null) {
            return null;
        }
        $rules = $policy->rules;
        // A fee on top of the consultation fee cannot be charged yet (D-47 Q1), so it is not shown as due.
        if ($rules['reservation_fee_deductible'] === false) {
            $rules['reservation_fee_type'] = null;
        }
        $terms = $this->calculator->calculate($slot->feeAmount, $hmo, $rules);
        $options = array_values(array_filter($terms->options, fn ($option) => $option->choice === PaymentChoice::FullOnline));

        $hours = $rules['cancellation_rule'] === 'DEADLINE' ? $rules['free_cancellation_hours'] : null;
        $hours ??= (int) ($slot->policy['free_cancellation_hours'] ?? config('appointments.policy_defaults.free_cancellation_hours'));

        $hash = hash('sha256', (string) json_encode([
            $hmo ? 'HMO' : 'SELF_PAY', $slot->currency, $terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue,
            array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue], $options), 'AUTO', 'DEADLINE', $hours,
        ]));

        return new SlotTerms($terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $options,
            $slot->currency, 'AUTO', 'DEADLINE', $hours, $policy->policyIds, $hash);
    }
}
