<?php

namespace App\Modules\Appointments\Http\Resources;

use App\Modules\Appointments\DTOs\PaymentOption;
use App\Modules\Appointments\DTOs\SlotTerms;
use App\Modules\Appointments\Services\BookingTermsCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Booking terms of a held time. Money in centavos. */
final class HoldTermsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var SlotTerms $terms */
        $terms = $this->resource['terms'];
        /** @var CarbonImmutable $startsAt */
        $startsAt = $this->resource['starts_at'];
        /** @var CarbonImmutable $expiresAt */
        $expiresAt = $this->resource['hold_expires_at'];
        $money = fn (int $amount): array => ['amount' => $amount, 'currency' => $terms->currency];

        return [
            'reservation_id' => (string) $this->resource['reservation_id'],
            /** @var 'SELF_PAY'|'HMO' */
            'payer_type' => (string) $this->resource['payer_type'],
            /** Send it back as `accepted_terms` when booking. */
            'terms_hash' => $terms->hash,
            /** @var array{amount: int, currency: string} */
            'consultation_fee' => $money($terms->consultationFee),
            /**
             * 0 when there is none.
             *
             * @var array{amount: int, currency: string}
             */
            'reservation_fee' => $money($terms->reservationFee),
            /**
             * Whether the reservation fee is part of the consultation fee.
             *
             * @var bool
             */
            'reservation_fee_deductible' => $terms->deductible,
            /**
             * What the clinic's follow-up rule took off the reservation fee, because the records show an earlier completed visit; 0 when
             * it took nothing. With `reservation_fee` 0 this is the whole fee: waived.
             *
             * @var array{amount: int, currency: string}
             */
            'follow_up_reduction' => $money($terms->followUpReduction),
            /**
             * What the visit costs in all, wherever it is paid. For payer_type HMO it is the consultation fee the HMO is asked to cover,
             * not money the patient owes: do not show it as due.
             *
             * @var array{amount: int, currency: string}
             */
            'total_due' => $money($terms->totalDue),
            /**
             * Empty when the patient has nothing to pay (a free or an HMO visit).
             *
             * `approval_mode` is on `CLINIC`, and on every choice where the clinic approves by hand: it approves those too, after the
             * online payment. A choice without it takes the booking's `approval_mode`.
             *
             * @var list<array{choice: 'CLINIC'|'RESERVATION_FEE'|'FULL_ONLINE', online_due: array{amount: int, currency: string}, at_clinic_due: array{amount: int, currency: string}, approval_mode?: 'AUTO'|'MANUAL'}>
             */
            'payment_options' => array_map(fn (PaymentOption $option) => [
                'choice' => $option->choice->value,
                'online_due' => $money($option->onlineDue),
                'at_clinic_due' => $money($option->atClinicDue),
                ...($option->approvalMode === null ? [] : ['approval_mode' => $option->approvalMode]),
            ], $terms->options),
            /** @var 'AUTO'|'MANUAL' */
            'approval_mode' => $terms->approvalMode,
            'cancellation' => [
                /** @var 'FREE'|'DEADLINE'|'NON_REFUNDABLE' */
                'rule' => $terms->cancellationRule,
                /** @var int */
                'free_cancellation_hours' => $terms->freeCancellationHours,
                /**
                 * The last moment of a free cancel for this time (the start itself under `FREE`). Null when the reservation fee is never
                 * returned to a patient who cancels (`NON_REFUNDABLE`).
                 *
                 * @var string|null
                 */
                'free_cancel_until' => $terms->cancellationRule === 'NON_REFUNDABLE' && $terms->reservationFee > 0
                    ? null : $startsAt->subHours($terms->freeCancellationHours)->utc()->toIso8601ZuluString(),
                /**
                 * What a patient who cancels after that does not get back; all other money paid online is returned. 0: nothing is kept.
                 * A cancel by the clinic or doctor, a declined booking and one they did not answer in time return everything.
                 *
                 * @var array{amount: int, currency: string}
                 */
                'kept_after_deadline' => $money(BookingTermsCalculator::keptOnLateCancel($terms->reservationFee, $terms->cancellationRule)),
            ],
            'no_show' => [
                /** @var int Minutes after the start before the visit can be recorded as missed. */
                'late_grace_minutes' => $terms->lateGraceMinutes,
                /** @var int The share of the reservation fee a missed visit gets back. */
                'refund_percent' => $terms->noShowRefundPercent,
                /** @var array{amount: int, currency: string} What a missed visit does not get back of the money paid online. */
                'kept' => $money(BookingTermsCalculator::keptOnNoShow($terms->reservationFee, $terms->noShowRefundPercent)),
            ],
            'hold_expires_at' => $expiresAt->utc()->toIso8601ZuluString(),
        ];
    }
}
