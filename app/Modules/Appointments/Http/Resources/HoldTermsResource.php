<?php

namespace App\Modules\Appointments\Http\Resources;

use App\Modules\Appointments\DTOs\PaymentOption;
use App\Modules\Appointments\DTOs\SlotTerms;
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
            'payer_type' => (string) $this->resource['payer_type'],
            /** Send it back as `accepted_terms` when booking. */
            'terms_hash' => $terms->hash,
            'consultation_fee' => $money($terms->consultationFee),
            /** 0 when there is none. */
            'reservation_fee' => $money($terms->reservationFee),
            /** Whether the reservation fee is part of the consultation fee. */
            'reservation_fee_deductible' => $terms->deductible,
            'total_due' => $money($terms->totalDue),
            /** Empty when there is nothing to pay online (a free or an HMO visit). */
            'payment_options' => array_map(fn (PaymentOption $option) => [
                'choice' => $option->choice->value,
                'online_due' => $money($option->onlineDue),
                'at_clinic_due' => $money($option->atClinicDue),
            ], $terms->options),
            'approval_mode' => $terms->approvalMode,
            'cancellation' => [
                'rule' => $terms->cancellationRule,
                'free_cancellation_hours' => $terms->freeCancellationHours,
                /** The last moment of a free cancel for this time. */
                'free_cancel_until' => $startsAt->subHours($terms->freeCancellationHours)->utc()->toIso8601ZuluString(),
            ],
            'hold_expires_at' => $expiresAt->utc()->toIso8601ZuluString(),
        ];
    }
}
