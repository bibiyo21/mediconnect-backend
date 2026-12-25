<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use Carbon\CarbonImmutable;

/**
 * The only judge of a booking's terms (booking fees increment 5). The terms endpoint and the booking both ask here, so they cannot differ.
 *
 * The terms state only what a booking does today: a priced self-pay visit is paid online in full (pay at clinic and paying the reservation
 * fee alone are increments 7 and 8), there is no follow-up waiver yet (increment 11), and the only cancellation rule applied is a deadline
 * in hours (the other rules change refunds, increment 10). A clinic's approval applies to a free self-pay visit only: an HMO visit is
 * confirmed at once (D-10), and a paid one waits for the clinic from increment 9.
 */
final class SlotTermsResolver
{
    public function __construct(private readonly BookableSlots $slots, private readonly BookingTermsCalculator $calculator) {}

    /**
     * The terms in force at $at, the time the slot was read at. Null while the platform switch is off: there are then no terms to accept.
     *
     * @throws SlotUnavailable the clinic approves by hand and the start is too close for it to answer
     */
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

        $mode = ! $hmo && $slot->feeAmount === 0 && $rules['approval_mode'] === 'MANUAL' ? 'MANUAL' : 'AUTO';
        $confirmBy = $mode === 'MANUAL' ? $this->confirmBy($slot, $at) : null;

        $hash = hash('sha256', (string) json_encode([
            $hmo ? 'HMO' : 'SELF_PAY', $slot->currency, $terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue,
            array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue], $options), $mode, 'DEADLINE', $hours,
        ]));

        return new SlotTerms($terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $options,
            $slot->currency, $mode, 'DEADLINE', $hours, $policy->policyIds, $hash, $confirmBy);
    }

    /** How long the clinic has (D-10): the confirmation hours, but never past the start less the booking notice. */
    private function confirmBy(BookableSlot $slot, CarbonImmutable $at): CarbonImmutable
    {
        $confirmBy = $at->addHours((int) $slot->policy['confirmation_hold_hours'])
            ->min($slot->startsAt->subMinutes((int) $slot->policy['min_booking_notice_minutes']))->startOfSecond();
        if ($confirmBy->lte($at)) {
            throw new SlotUnavailable('This time is too close for the clinic to approve it. Please choose a later time.');
        }

        return $confirmBy;
    }
}
