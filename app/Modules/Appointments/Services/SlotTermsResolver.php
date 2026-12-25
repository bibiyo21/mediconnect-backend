<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\DTOs\BookingTerms;
use App\Modules\Appointments\DTOs\PaymentOption;
use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use Carbon\CarbonImmutable;

/**
 * The only judge of a booking's terms (booking fees increment 5). The terms endpoint and the booking both ask here, so they cannot differ.
 *
 * The terms state only what a booking does today: a priced self-pay visit is paid online in full; or, when the clinic takes money there, at
 * the clinic (no reservation fee asked) or its deductible reservation fee online and the rest at the clinic (increment 8). A follow-up that
 * `FollowUpProof` finds pays less or no reservation fee (increment 11), and the only cancellation rule applied is a deadline in hours (the other rules change refunds, increment 10). A clinic's approval
 * applies to a visit with nothing due online, free or paid at the clinic: an HMO visit is confirmed at once (D-10), and one that pays
 * anything online waits for the clinic from increment 9.
 */
final class SlotTermsResolver
{
    public function __construct(
        private readonly BookableSlots $slots,
        private readonly BookingTermsCalculator $calculator,
        private readonly FollowUpProof $followUps,
    ) {}

    /**
     * The terms in force at $at, the time the slot was read at. Null while the platform switch is off: there are then no terms to accept.
     *
     * @param  bool  $feeWaived  the booking's reservation fee was waived by staff: the terms without any (increment 12)
     *
     * @throws SlotUnavailable a free visit of a clinic that approves by hand starts too soon for it to answer
     */
    public function for(BookableSlot $slot, string $patientProfileId, bool $hmo, CarbonImmutable $at, bool $feeWaived = false): ?SlotTerms
    {
        $policy = $this->slots->bookingPolicy($slot, $at);
        if ($policy === null) {
            return null;
        }
        $rules = $feeWaived ? [...$policy->rules, 'reservation_fee_type' => null] : $policy->rules;
        // Looked up only where it can change something: a self-pay visit with a price, a fee and a rule that reduces it.
        $proof = ! $hmo && $slot->feeAmount > 0 && in_array($rules['followup_rule'], ['REDUCED', 'WAIVED'], true)
            && in_array($rules['reservation_fee_type'], ['FIXED', 'PERCENT'], true)
                ? $this->followUps->find($patientProfileId, $slot, $rules) : null;
        $approves = ! $hmo && $rules['approval_mode'] === 'MANUAL';
        // Null when the clinic can no longer answer in time: paying at the clinic, which it must approve, is then not offered.
        $deadline = $approves ? $this->confirmBy($slot, $at) : null;
        if ($proof !== null) {
            $closed = $approves && $deadline === null;
            [$with, $without] = [$this->ways($slot, $hmo, $rules, true, $closed), $this->ways($slot, $hmo, $rules, false, $closed)];
            $offered = array_column($with, 0);
            $lost = array_diff(array_column($without, 0), $offered);
            // A rule that leaves every way to pay and its amounts as they were gives the patient nothing: the standard terms, and no waiver
            // to record (review book11 F-2). Nor may it take away paying the fee alone where paying at the clinic does not replace it
            // (review book8 A-1).
            if ($with === $without || ($lost !== [] && ! in_array(PaymentChoice::Clinic->value, $offered, true))) {
                $proof = null;
            }
        }
        [$asked, $terms] = $this->calculated($slot, $hmo, $rules, $proof !== null);
        $atClinic = in_array(PaymentChoice::Clinic, array_column($asked->options, 'choice'), true);
        // Paying at the clinic comes from the rules as asked (below); the rest from the rules as they can be charged.
        $options = array_values(array_filter($terms->options, fn ($option) => $option->choice !== PaymentChoice::Clinic));

        $hours = $rules['cancellation_rule'] === 'DEADLINE' ? $rules['free_cancellation_hours'] : null;
        $hours ??= (int) ($slot->policy['free_cancellation_hours'] ?? config('appointments.policy_defaults.free_cancellation_hours'));

        $confirmBy = $atClinic || $slot->feeAmount === 0 ? $deadline : null;
        $mode = $approves && $slot->feeAmount === 0 ? 'MANUAL' : 'AUTO';
        if ($mode === 'MANUAL' && $confirmBy === null) {
            throw new SlotUnavailable('This time is too close for the clinic to approve it. Please choose a later time.');
        }
        // Too close for the clinic to answer: a priced visit can still be paid online.
        if ($atClinic && (! $approves || $confirmBy !== null)) {
            array_unshift($options, new PaymentOption(PaymentChoice::Clinic, 0, $terms->totalDue, $approves ? 'MANUAL' : 'AUTO'));
        }

        $hash = hash('sha256', (string) json_encode([
            $hmo ? 'HMO' : 'SELF_PAY', $slot->currency, $terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $asked->reduction,
            array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue, $option->approvalMode], $options), $mode, 'DEADLINE', $hours,
        ]));

        return new SlotTerms($terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $options,
            $slot->currency, $mode, 'DEADLINE', $hours, $policy->policyIds, $hash, $confirmBy,
            $asked->reduction, $asked->reduction > 0 ? $proof : null, $asked->reduction > 0 ? $policy->followupPolicyId : null);
    }

    /**
     * The terms as the clinic's rules ask for them, and as they can be charged: a fee on top of the consultation fee cannot be charged yet
     * (D-47 Q1), so it is not shown as due, but a required one still rules out paying at the clinic.
     *
     * @param  array<string, mixed>  $rules
     * @return array{BookingTerms, BookingTerms} asked, chargeable
     */
    private function calculated(BookableSlot $slot, bool $hmo, array $rules, bool $followUp): array
    {
        $asked = $this->calculator->calculate($slot->feeAmount, $hmo, $rules, $followUp);
        if ($rules['reservation_fee_deductible'] === false) {
            $rules['reservation_fee_type'] = null;
        }

        return [$asked, $this->calculator->calculate($slot->feeAmount, $hmo, $rules, $followUp)];
    }

    /**
     * Each way to pay with its amounts, as the patient would be offered it.
     *
     * @param  bool  $clinicClosed  the clinic can no longer approve, so paying at the clinic is not offered
     * @param  array<string, mixed>  $rules
     * @return list<array{string, int, int}>
     */
    private function ways(BookableSlot $slot, bool $hmo, array $rules, bool $followUp, bool $clinicClosed): array
    {
        [$asked, $terms] = $this->calculated($slot, $hmo, $rules, $followUp);
        $options = [
            ...array_filter($asked->options, fn ($option) => ! $clinicClosed && $option->choice === PaymentChoice::Clinic),
            ...array_filter($terms->options, fn ($option) => $option->choice !== PaymentChoice::Clinic),
        ];

        return array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue], $options);
    }

    /** How long the clinic has (D-10): the confirmation hours, but never past the start less the booking notice. Null when that has passed. */
    private function confirmBy(BookableSlot $slot, CarbonImmutable $at): ?CarbonImmutable
    {
        $confirmBy = $at->addHours((int) $slot->policy['confirmation_hold_hours'])
            ->min($slot->startsAt->subMinutes((int) $slot->policy['min_booking_notice_minutes']))->startOfSecond();

        return $confirmBy->gt($at) ? $confirmBy : null;
    }
}
