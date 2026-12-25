<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;

/**
 * Picks the commission rule in force when a payment is captured (D-21) and snapshots it on the payment. The most specific scope wins
 * (SERVICE, then DOCTOR, then CLINIC, then PLATFORM); within a scope the database allows one rule at a time per currency. This class only
 * reads rules; the PLATFORM rule is changed by CommissionRuleAdmin (the other scopes are seeded only). The snapshot is the record: a later change of rules never touches a captured payment.
 */
final class CommissionRules
{
    private const BASIS = 10000;

    /**
     * Writes the snapshot once per payment and returns the commission in minor units. A second call changes nothing and returns the
     * amount already recorded, so a replayed capture cannot post it twice. Call under the payment's row lock, in the capture's transaction.
     */
    public function snapshot(Payment $payment, PayableAppointment $appointment): int
    {
        $recorded = DB::table('payment_commission_snapshots')->where('payment_id', $payment->id)->value('commission_amount');
        if ($recorded !== null) {
            return (int) $recorded;
        }
        $rule = $this->resolve($appointment, $payment->currency, $payment->paid_at ?? now());
        $commission = self::commissionOn($payment->amount, $rule);
        DB::table('payment_commission_snapshots')->insert([
            'payment_id' => $payment->id, 'platform_commission_id' => $rule?->id, 'scope_type' => $rule?->scope_type,
            'rate_basis_points' => $rule?->rate_basis_points, 'fixed_amount' => $rule?->fixed_amount,
            // No rule at all is a configuration gap, not a reason to charge anyone: no commission, the platform bears the fee.
            'gateway_fee_bearer' => $rule === null ? 'PLATFORM' : $rule->gateway_fee_bearer, 'captured_amount' => $payment->amount,
            'commission_amount' => $commission, 'currency' => $payment->currency,
        ]);

        return $commission;
    }

    /**
     * The commission of a rule on an amount (financial-ledger.md §3.1); none without a rule.
     *
     * @param  object{rate_basis_points: int|null, fixed_amount: int|null}|null  $rule
     */
    public static function commissionOn(int $amount, ?object $rule): int
    {
        return $rule === null ? 0 : min($amount, self::share($amount, (int) ($rule->rate_basis_points ?? 0), self::BASIS) + (int) ($rule->fixed_amount ?? 0));
    }

    /**
     * The part of a commission returned with a refund, in proportion to the refunded share of the captured amount: floor(C × refunded / captured),
     * counted over everything refunded so far, less what was already returned. The total returned never exceeds C and equals C once the
     * whole captured amount is refunded, whatever the order and size of the refunds. The platform keeps the rounding remainder.
     */
    public function reversalFor(string $paymentId, string $refundId, int $refundAmount): int
    {
        $snapshot = DB::table('payment_commission_snapshots')->where('payment_id', $paymentId)->first();
        if ($snapshot === null || (int) $snapshot->commission_amount === 0) {
            return 0;
        }
        // Only the refunds of an ended booking release the doctor's share (SystemRefunds posts REVERSAL and ADJUSTMENT for them alone), so only they
        // share this commission. Any new refund kind that touches DOCTOR_PAYABLE must be counted here the same way.
        $before = (int) DB::table('refunds')->where('payment_id', $paymentId)->where('status', 'SUCCEEDED')->where('id', '!=', $refundId)
            ->whereIn('reason_code', Refund::BOOKING_ENDED_REASONS)->sum('amount');
        // Only reversals of this payment's COMMISSION posting count as returned commission, not a reversal of any other posting.
        $returned = (int) DB::table('payment_transactions')->where('payment_id', $paymentId)->where('transaction_type', 'REVERSAL')
            ->whereIn('reverses_transaction_id', DB::table('payment_transactions')->select('id')->where('payment_id', $paymentId)->where('transaction_type', 'COMMISSION'))->sum('amount');

        return self::reversal((int) $snapshot->commission_amount, (int) $snapshot->captured_amount, $before, $refundAmount, $returned);
    }

    /** Pure rule behind reversalFor(): what this refund returns, given the commission, the captured amount, what was refunded and returned before. */
    public static function reversal(int $commission, int $captured, int $refundedBefore, int $refundAmount, int $returned): int
    {
        $target = self::share($commission, min($captured, $refundedBefore + $refundAmount), $captured);

        return max(0, min($target, $commission) - $returned);
    }

    /**
     * floor(amount × numerator / denominator) for non-negative integers. The product is formed with bcmath (arbitrary precision), so it cannot
     * overflow 64 bits whatever the amounts; the result is at most `amount` when numerator <= denominator.
     */
    public static function share(int $amount, int $numerator, int $denominator): int
    {
        return (int) bcdiv(bcmul((string) $amount, (string) $numerator), (string) $denominator, 0);
    }

    /**
     * The rule in force at that moment for this booking, or null when none is configured.
     *
     * @return object{id: string, scope_type: string, rate_basis_points: int|null, fixed_amount: int|null, gateway_fee_bearer: string}|null
     */
    public function resolve(PayableAppointment $appointment, string $currency, \DateTimeInterface $at): ?object
    {
        /** @var object{id: string, scope_type: string, rate_basis_points: int|null, fixed_amount: int|null, gateway_fee_bearer: string}|null $rule */
        $rule = DB::table('platform_commissions')
            ->where('currency', $currency)->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $at))
            ->where(function ($q) use ($appointment) {
                $q->where('scope_type', 'PLATFORM');
                foreach (['SERVICE' => $appointment->doctorServiceId, 'DOCTOR' => $appointment->doctorProfileId, 'CLINIC' => $appointment->clinicId] as $scope => $id) {
                    if ($id !== null) {
                        $q->orWhere(fn ($w) => $w->where('scope_type', $scope)->where('scope_id', $id));
                    }
                }
            })
            ->orderByRaw("CASE scope_type WHEN 'SERVICE' THEN 1 WHEN 'DOCTOR' THEN 2 WHEN 'CLINIC' THEN 3 ELSE 4 END")
            ->orderByDesc('effective_from')->first();

        return $rule;
    }
}
