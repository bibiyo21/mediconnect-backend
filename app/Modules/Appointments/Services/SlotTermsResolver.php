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
 * `FollowUpProof` finds pays less or no reservation fee (increment 11). The cancellation rule is the clinic's (increment 10): free until
 * the start, free until a deadline, or a reservation fee that is never returned; the terms also carry what a missed visit returns and the
 * late grace, so a later change of a setting changes nothing for a booking. A clinic's approval
 * applies to every self-pay visit, paid online or not (increment 9); an HMO visit is confirmed at once (D-10).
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
        // HAG-169: a clinic that approves by hand gets its open hour to answer, or the time is not booked there, however it is paid.
        $deadline = $approves ? $this->slots->answerDeadline($slot->doctorProfileId, $slot->clinicLocationId, $at, $slot->startsAt,
            (int) $slot->policy['confirmation_hold_hours'], (int) $slot->policy['min_booking_notice_minutes']) : null;
        if ($approves && $deadline === null) {
            throw new SlotUnavailable('This time is too close for the clinic to approve it. Please choose a later time.');
        }
        // A rule that leaves every way to pay and its amounts as they were gives the patient nothing: the standard terms, and no waiver
        // to record (review book11 F-2).
        if ($proof !== null && $this->ways($slot, $hmo, $rules, true) === $this->ways($slot, $hmo, $rules, false)) {
            $proof = null;
        }
        [$asked, $terms] = $this->calculated($slot, $hmo, $rules, $proof !== null);
        $atClinic = in_array(PaymentChoice::Clinic, array_column($asked->options, 'choice'), true);
        // Paying at the clinic comes from the rules as asked (below); the rest from the rules as they can be charged.
        $options = array_values(array_filter($terms->options, fn ($option) => $option->choice !== PaymentChoice::Clinic));

        $rule = (string) ($rules['cancellation_rule'] ?? 'DEADLINE');
        // A fee that is never returned keeps the platform's hours: they still say until when the patient may move the booking.
        $hours = match ($rule) {
            'FREE' => 0,
            'DEADLINE' => $rules['free_cancellation_hours'],
            default => null,
        };
        $policyValue = fn (string $field): int => (int) ($slot->policy[$field] ?? config("appointments.policy_defaults.{$field}"));
        $hours = (int) ($hours ?? $policyValue('free_cancellation_hours'));
        [$percent, $grace] = [$policyValue('noshow_refund_percent'), $policyValue('late_grace_minutes')];

        $mode = $approves ? 'MANUAL' : 'AUTO';
        if ($atClinic) {
            array_unshift($options, new PaymentOption(PaymentChoice::Clinic, 0, $terms->totalDue, $mode));
        }
        // Booking fees increment 9: where the clinic approves, it approves every way to pay, paid online or not.
        if ($approves) {
            $options = array_map(fn (PaymentOption $option) => new PaymentOption($option->choice, $option->onlineDue, $option->atClinicDue, $mode), $options);
        }

        $hash = hash('sha256', (string) json_encode([
            $hmo ? 'HMO' : 'SELF_PAY', $slot->currency, $terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $asked->reduction,
            array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue, $option->approvalMode], $options), $mode, $rule, $hours, $percent, $grace,
        ]));

        return new SlotTerms($terms->consultationFee, $terms->reservationFee, $terms->deductible, $terms->totalDue, $options,
            $slot->currency, $mode, $rule, $hours, $policy->policyIds, $hash, $deadline,
            $asked->reduction, $asked->reduction > 0 ? $proof : null, $asked->reduction > 0 ? $policy->followupPolicyId : null, $percent, $grace);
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
     * @param  array<string, mixed>  $rules
     * @return list<array{string, int, int}>
     */
    private function ways(BookableSlot $slot, bool $hmo, array $rules, bool $followUp): array
    {
        [$asked, $terms] = $this->calculated($slot, $hmo, $rules, $followUp);
        $options = [
            ...array_filter($asked->options, fn ($option) => $option->choice === PaymentChoice::Clinic),
            ...array_filter($terms->options, fn ($option) => $option->choice !== PaymentChoice::Clinic),
        ];

        return array_map(fn ($option) => [$option->choice->value, $option->onlineDue, $option->atClinicDue], $options);
    }
}
