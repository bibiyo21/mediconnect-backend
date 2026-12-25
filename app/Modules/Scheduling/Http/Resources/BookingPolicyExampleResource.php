<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Appointments\DTOs\BookingTerms;
use App\Modules\Appointments\DTOs\PaymentOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Example amounts of one scope for a sample consultation fee. Money in centavos.
 *
 * @property array{scope_type: string, scope_id: string, source: 'SAVED'|'PROPOSED', settings_enabled: bool, currency: string, terms: BookingTerms} $resource
 */
final class BookingPolicyExampleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $terms = $this->resource['terms'];
        $money = fn (int $amount): array => ['amount' => $amount, 'currency' => $this->resource['currency']];

        return [
            /** @var 'CLINIC_LOCATION'|'SERVICE_MODE' */
            'scope_type' => $this->resource['scope_type'],
            /** @var string */
            'scope_id' => $this->resource['scope_id'],
            /**
             * PROPOSED: worked out from settings that are not saved.
             *
             * @var 'SAVED'|'PROPOSED'
             */
            'source' => $this->resource['source'],
            /**
             * Whether bookings use clinic settings at all. While false, these amounts are not what a patient pays today.
             *
             * @var bool
             */
            'settings_enabled' => $this->resource['settings_enabled'],
            /** @var array{amount: int, currency: string} */
            'consultation_fee' => $money($terms->consultationFee),
            /** @var array{amount: int, currency: string} */
            'reservation_fee' => $money($terms->reservationFee),
            /**
             * What the follow-up rule took off the reservation fee.
             *
             * @var array{amount: int, currency: string}
             */
            'reservation_fee_reduction' => $money($terms->reduction),
            /** @var bool */
            'reservation_fee_deductible' => $terms->deductible,
            /** @var array{amount: int, currency: string} */
            'total_due' => $money($terms->totalDue),
            /**
             * The ways to pay these settings allow. A booking takes FULL_ONLINE only until pay at clinic and reservation fees are built.
             *
             * @var list<array{choice: 'CLINIC'|'RESERVATION_FEE'|'FULL_ONLINE', online_due: array{amount: int, currency: string}, at_clinic_due: array{amount: int, currency: string}}>
             */
            'payment_options' => array_map(fn (PaymentOption $option) => [
                'choice' => $option->choice->value,
                'online_due' => $money($option->onlineDue),
                'at_clinic_due' => $money($option->atClinicDue),
            ], $terms->options),
        ];
    }
}
