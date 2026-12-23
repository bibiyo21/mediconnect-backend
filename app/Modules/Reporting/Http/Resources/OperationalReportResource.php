<?php

namespace App\Modules\Reporting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Aggregates only: no patient, doctor, appointment, payment or clinic identifiers.
 *
 * @property array{
 *   from: string,
 *   to: string,
 *   timezone: string,
 *   global: bool,
 *   bookings: array{total: int, reached_confirmed: int, by_status: array<string, int>},
 *   money: array{captured: list<array{currency: string, count: int, amount: int, formatted: string}>, refunds: list<array{status: string, currency: string, count: int, amount: int, formatted: string}>, outside_books: list<array{currency: string, count: int, amount: int, formatted: string|null}>, clinic_payments: list<array{currency: string, count: int, collected: int, collected_formatted: string, commission_owed: int|null, commission_owed_formatted: string|null}>}|null
 * } $resource
 */
final class OperationalReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $money = $this->resource['money'];

        return [
            'period' => [
                'from' => (string) $this->resource['from'],
                'to' => (string) $this->resource['to'],
                'timezone' => (string) $this->resource['timezone'],
            ],
            /** `OWN`: only your own appointments as a doctor and those of your clinic locations. */
            'scope' => $this->resource['global'] ? 'GLOBAL' : 'OWN',
            /** Bookings made in the period, in their status now. */
            'bookings' => [
                'total' => (int) $this->resource['bookings']['total'],
                /** How many of them have been `CONFIRMED` at some time. */
                'reached_confirmed' => (int) $this->resource['bookings']['reached_confirmed'],
                /** @var array{PENDING_PAYMENT: int, PENDING_CONFIRMATION: int, CONFIRMED: int, CHECKED_IN: int, IN_PROGRESS: int, COMPLETED: int, CANCELLED: int, EXPIRED: int, NO_SHOW: int, INTERRUPTED: int} */
                'by_status' => $this->resource['bookings']['by_status'],
            ],
            /** Null means withheld (no `payments.view` for this scope), not zero. `amount` is integer minor units (D-18); `formatted` is the display string from the shared Money object. */
            'money' => $money === null ? null : [
                /** @var list<array{currency: string, count: int, amount: int, formatted: string}> Payments captured in the period, before refunds. */
                'captured' => $money['captured'],
                /** @var list<array{status: 'REQUESTED'|'APPROVED'|'PROCESSING'|'SUCCEEDED'|'FAILED'|'REJECTED'|'CLOSED', currency: string, count: int, amount: int, formatted: string}> Refunds requested in the period, by their state now. */
                'refunds' => $money['refunds'],
                /** @var list<array{currency: string, count: int, amount: int, formatted: string|null}> What the provider's statement shows and the books do not, for refunds requested in the period (D-10g): returns after the first, and named amounts that were not booked. `formatted` is null when the provider named no usable currency. */
                'outside_books' => $money['outside_books'],
                /** @var list<array{currency: string, count: int, collected: int, collected_formatted: string, commission_owed: int|null, commission_owed_formatted: string|null}> Payments recorded in the period that clinics took at their desks, voided ones left out. The platform never held this money. `commission_owed` is what clinics owe on them, not money received; null when withheld. For a doctor who also manages a clinic it covers the managed locations only, while `collected` also includes the doctor's own visits elsewhere: the two are not a rate. */
                'clinic_payments' => $money['clinic_payments'],
            ],
        ];
    }
}
