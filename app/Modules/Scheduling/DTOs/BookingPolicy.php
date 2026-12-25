<?php

namespace App\Modules\Scheduling\DTOs;

/** The clinic's booking settings that apply to one slot (`SchedulingPolicies::bookingRules()`), and the policy rows they were read from. */
final readonly class BookingPolicy
{
    /**
     * @param  array{approval_mode: string|null, pay_at_clinic: bool|null, desk_methods: list<string>|null, cancellation_rule: string|null,
     *     reservation_fee_type: string|null, reservation_fee_amount: int|null, reservation_fee_basis_points: int|null, reservation_fee_deductible: bool|null,
     *     followup_rule: string|null, followup_basis_points: int|null, followup_applies_to: string|null, followup_scope: string|null, followup_window_days: int|null,
     *     free_cancellation_hours: int|null}  $rules
     * @param  list<string>  $policyIds
     */
    public function __construct(
        public array $rules,
        public array $policyIds,
        /** The row whose follow-up rule is in `rules`; null when none sets one. */
        public ?string $followupPolicyId = null,
    ) {}
}
