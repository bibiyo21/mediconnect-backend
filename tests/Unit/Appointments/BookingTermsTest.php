<?php

use App\Modules\Appointments\DTOs\BookingTerms;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Services\BookingTermsCalculator;

/*
 * Booking fees increment 3 (docs/decisions/booking-fees-design.md section 5): the decision matrix and the worked amounts. Integer centavos
 * and basis points only. A required reservation fee is paid online before confirmation; with no fee or a waiver the patient may pay at the clinic.
 */

function terms(int $consultation, array $rules = [], bool $hmo = false, bool $followUpEligible = false): BookingTerms
{
    return (new BookingTermsCalculator)->calculate($consultation, $hmo, $rules, $followUpEligible);
}

function fixed_fee(int $amount, bool $deductible = true, array $more = []): array
{
    return ['reservation_fee_type' => 'FIXED', 'reservation_fee_amount' => $amount, 'reservation_fee_deductible' => $deductible, ...$more];
}

function percent_fee(int $basisPoints, bool $deductible = true): array
{
    return ['reservation_fee_type' => 'PERCENT', 'reservation_fee_basis_points' => $basisPoints, 'reservation_fee_deductible' => $deductible];
}

/** @return array<string, array{0: int, 1: int}> choice => [online, at the clinic] */
function choices(BookingTerms $terms): array
{
    $choices = [];
    foreach ($terms->options as $option) {
        $choices[$option->choice->value] = [$option->onlineDue, $option->atClinicDue];
    }

    return $choices;
}

it('gives the worked amounts of the design', function (int $consultation, array $rules, bool $eligible, int $reservation, int $online, int $atClinic, int $total, PaymentChoice $choice) {
    $terms = terms($consultation, $rules, followUpEligible: $eligible);
    $option = $terms->option($choice);

    expect([$terms->consultationFee, $terms->reservationFee, $option?->onlineDue, $option?->atClinicDue, $terms->totalDue])
        ->toBe([$consultation, $reservation, $online, $atClinic, $total]);
})->with([
    'no fee, pay at clinic' => [100000, [], false, 0, 0, 100000, 100000, PaymentChoice::Clinic],
    'fixed 200.00, deductible' => [100000, fixed_fee(20000), false, 20000, 20000, 80000, 100000, PaymentChoice::ReservationFee],
    'fixed 200.00, non-deductible' => [100000, fixed_fee(20000, false), false, 20000, 20000, 100000, 120000, PaymentChoice::ReservationFee],
    '20% of 999.99, deductible' => [99999, percent_fee(2000), false, 19999, 19999, 80000, 99999, PaymentChoice::ReservationFee],
    'follow-up at half of 200.00' => [100000, fixed_fee(20000, true, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]), true, 10000, 10000, 90000, 100000, PaymentChoice::ReservationFee],
    'waived' => [100000, fixed_fee(20000, true, ['followup_rule' => 'WAIVED']), true, 0, 0, 100000, 100000, PaymentChoice::Clinic],
    'everything online, deductible' => [100000, fixed_fee(20000), false, 20000, 100000, 0, 100000, PaymentChoice::FullOnline],
]);

it('offers the choices of the decision matrix', function (int $consultation, array $rules, bool $hmo, bool $eligible, array $expected) {
    expect(choices(terms($consultation, $rules, $hmo, $eligible)))->toBe($expected);
})->with([
    'HMO: no reservation fee, nothing to choose' => [100000, fixed_fee(20000), true, false, []],
    'self-pay, consultation fee 0: nothing to pay' => [0, fixed_fee(20000, false), false, false, []],
    'no reservation fee: clinic or everything online' => [100000, ['reservation_fee_type' => 'NONE'], false, false, ['CLINIC' => [0, 100000], 'FULL_ONLINE' => [100000, 0]]],
    'no settings at all (D-47 Q6)' => [100000, [], false, false, ['CLINIC' => [0, 100000], 'FULL_ONLINE' => [100000, 0]]],
    'required fee: never pay at clinic for the fee' => [100000, fixed_fee(20000), false, false, ['RESERVATION_FEE' => [20000, 80000], 'FULL_ONLINE' => [100000, 0]]],
    'waived: clinic or online' => [100000, fixed_fee(20000, true, ['followup_rule' => 'WAIVED']), false, true, ['CLINIC' => [0, 100000], 'FULL_ONLINE' => [100000, 0]]],
    'reduced: the reduced fee or everything' => [100000, percent_fee(2000) + ['followup_rule' => 'REDUCED', 'followup_basis_points' => 2500], false, true, ['RESERVATION_FEE' => [5000, 95000], 'FULL_ONLINE' => [100000, 0]]],
    'online only, no fee: no clinic choice' => [100000, ['pay_at_clinic' => false], false, false, ['FULL_ONLINE' => [100000, 0]]],
    'online only, with a fee: no balance for the desk' => [100000, fixed_fee(20000, true, ['pay_at_clinic' => false]), false, false, ['FULL_ONLINE' => [100000, 0]]],
    'online only, waived' => [100000, fixed_fee(20000, true, ['pay_at_clinic' => false, 'followup_rule' => 'WAIVED']), false, true, ['FULL_ONLINE' => [100000, 0]]],
    'fee equal to the consultation: one choice' => [20000, fixed_fee(20000), false, false, ['FULL_ONLINE' => [20000, 0]]],
    'non-deductible: everything is the total' => [100000, fixed_fee(20000, false), false, false, ['RESERVATION_FEE' => [20000, 100000], 'FULL_ONLINE' => [120000, 0]]],
]);

it('charges the standard fee when the follow-up rule does not apply', function (array $followup, bool $eligible) {
    $terms = terms(100000, fixed_fee(20000, true, $followup), followUpEligible: $eligible);

    expect([$terms->reservationFee, $terms->reduction])->toBe([20000, 0]);
})->with([
    'waived but not eligible' => [['followup_rule' => 'WAIVED'], false],
    'reduced but not eligible' => [['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000], false],
    'standard, eligible' => [['followup_rule' => 'STANDARD'], true],
    'no rule, eligible' => [[], true],
]);

it('rounds down to the centavo and drops a fee that rounds to zero', function (int $consultation, array $rules, bool $eligible, int $fee, int $reduction) {
    $terms = terms($consultation, $rules, followUpEligible: $eligible);

    expect([$terms->reservationFee, $terms->reduction])->toBe([$fee, $reduction])
        ->and($terms->option($fee === 0 ? PaymentChoice::Clinic : PaymentChoice::ReservationFee))->not->toBeNull();
})->with([
    '33.33% of 100 centavos' => [100, percent_fee(3333), false, 33, 0],
    'just under one centavo' => [9999, percent_fee(1), false, 0, 0],
    'exactly one centavo' => [10000, percent_fee(1), false, 1, 0],
    'half of one centavo, reduced' => [100000, fixed_fee(1, true, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]), true, 0, 1],
    'reduced down' => [100000, fixed_fee(999, true, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]), true, 499, 500],
    'reduced to all of it' => [100000, fixed_fee(20000, true, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 10000]), true, 20000, 0],
]);

it('keeps a deductible fee at or under the consultation fee, and reduces from there', function () {
    expect(terms(15000, fixed_fee(20000))->reservationFee)->toBe(15000)
        ->and(terms(10000, fixed_fee(20000, true, ['followup_rule' => 'REDUCED', 'followup_basis_points' => 5000]), followUpEligible: true)->reservationFee)->toBe(5000)
        // A non-deductible fee is an extra charge, so no such limit.
        ->and(terms(15000, fixed_fee(20000, false))->totalDue)->toBe(35000)
        ->and(terms(100_000_000, percent_fee(10000))->reservationFee)->toBe(100_000_000);
});

it('refuses a negative consultation fee', function () {
    terms(-1);
})->throws(InvalidArgumentException::class);
