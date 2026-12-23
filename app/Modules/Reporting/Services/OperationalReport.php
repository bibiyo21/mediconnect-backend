<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Users\Models\User;
use App\Shared\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Counts and sums only, never an identifier. Read-only (architecture.md §6.3 rule 4).
 *
 * Each figure is dated by its own event: bookings by when they were made, captured money by `paid_at`, refunds by when they were
 * requested (shown in their state now). Money is null unless the caller holds `payments.view` over everything the report counts.
 */
final class OperationalReport
{
    public function __construct(private readonly ReportScope $scope) {}

    /**
     * @return array{
     *   global: bool,
     *   bookings: array{total: int, reached_confirmed: int, by_status: array<string, int>},
     *   money: array{captured: list<array{currency: string, count: int, amount: int, formatted: string}>, refunds: list<array{status: string, currency: string, count: int, amount: int, formatted: string}>, outside_books: list<array{currency: string, count: int, amount: int, formatted: string|null}>, clinic_payments: list<array{currency: string, count: int, collected: int, collected_formatted: string, commission_owed: int|null, commission_owed_formatted: string|null}>}|null
     * }
     */
    public function for(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $global = $this->scope->isGlobal($user, 'reports.view');
        $doctorId = $global ? null : $this->scope->doctorId($user, 'reports.view');
        $locationIds = $global ? [] : $this->scope->locationIds($user, 'reports.view');
        abort_if(! $global && $doctorId === null && $locationIds === [], 403, 'You have no doctor profile or clinic to report on.');

        $money = $this->scope->isGlobal($user, 'payments.view') || (! $global
            && ($doctorId === null || $this->scope->doctorId($user, 'payments.view') === $doctorId)
            && array_diff($locationIds, $this->scope->locationIds($user, 'payments.view')) === []);

        $narrow = function (Builder $query) use ($global, $doctorId, $locationIds): Builder {
            if (! $global) {
                ReportScope::restrict($query, $doctorId, $locationIds);
            }

            return $query;
        };

        return [
            'global' => $global,
            'bookings' => $this->bookings($narrow, $start, $end),
            // A doctor sees what was recorded on their own visits, never the clinic's commission: that sum covers the caller's locations only.
            'money' => $money ? $this->money($narrow, $start, $end) + ['clinic_payments' => $this->clinicPayments($narrow, $start, $end, $global ? null : $locationIds)] : null,
        ];
    }

    /**
     * @param  callable(Builder): Builder  $narrow
     * @return array{total: int, reached_confirmed: int, by_status: array<string, int>}
     */
    private function bookings(callable $narrow, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = $narrow(DB::table('appointments'))
            ->where('appointments.created_at', '>=', $start)->where('appointments.created_at', '<', $end)
            ->selectRaw("appointments.status, count(*) AS total, count(*) FILTER (WHERE EXISTS (SELECT 1 FROM appointment_status_history h
                WHERE h.appointment_id = appointments.id AND h.to_status = 'CONFIRMED')) AS confirmed")
            ->groupBy('appointments.status')->get();

        $byStatus = array_fill_keys(array_column(AppointmentStatus::cases(), 'value'), 0);
        foreach ($rows as $row) {
            $byStatus[(string) $row->status] = (int) $row->total;
        }

        return [
            'total' => (int) $rows->sum('total'),
            'reached_confirmed' => (int) $rows->sum('confirmed'),
            'by_status' => $byStatus,
        ];
    }

    /**
     * Money clinics say patients paid at their desks (never held by the platform, so not part of `captured`), and the commission charged on
     * it, which the clinic owes and has not paid. Voided records are left out; dated by when recorded.
     *
     * @param  callable(Builder): Builder  $narrow
     * @param  list<string>|null  $commissionLocations  null for every location; empty withholds the commission
     * @return list<array{currency: string, count: int, collected: int, collected_formatted: string, commission_owed: int|null, commission_owed_formatted: string|null}>
     */
    private function clinicPayments(callable $narrow, CarbonImmutable $start, CarbonImmutable $end, ?array $commissionLocations): array
    {
        $query = $narrow(DB::table('clinic_payments')->join('appointments', 'appointments.id', '=', 'clinic_payments.appointment_id'))
            ->whereNull('clinic_payments.voided_at')
            ->where('clinic_payments.recorded_at', '>=', $start)->where('clinic_payments.recorded_at', '<', $end)
            ->selectRaw('clinic_payments.currency, count(*) AS total, sum(clinic_payments.amount_collected) AS collected')
            ->groupBy('clinic_payments.currency')->orderBy('clinic_payments.currency');
        if ($commissionLocations === null) {
            $query->selectRaw('sum(clinic_payments.commission_amount) AS owed');
        } elseif ($commissionLocations !== []) {
            $marks = implode(', ', array_fill(0, count($commissionLocations), '?'));
            $query->selectRaw("coalesce(sum(clinic_payments.commission_amount) FILTER (WHERE clinic_payments.clinic_location_id IN ({$marks})), 0) AS owed", $commissionLocations);
        }
        $money = fn (?int $amount, string $currency): ?string => $amount === null ? null : Money::of($amount, $currency)->format();

        return array_values($query->get()->map(function (stdClass $r) use ($money) {
            $owed = isset($r->owed) ? (int) $r->owed : null;

            return [
                'currency' => (string) $r->currency, 'count' => (int) $r->total,
                'collected' => (int) $r->collected, 'collected_formatted' => (string) $money((int) $r->collected, (string) $r->currency),
                'commission_owed' => $owed, 'commission_owed_formatted' => $money($owed, (string) $r->currency),
            ];
        })->all());
    }

    /**
     * @param  callable(Builder): Builder  $narrow
     * @return array{captured: list<array{currency: string, count: int, amount: int, formatted: string}>, refunds: list<array{status: string, currency: string, count: int, amount: int, formatted: string}>, outside_books: list<array{currency: string, count: int, amount: int, formatted: string|null}>}
     */
    private function money(callable $narrow, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $payments = fn (Builder $query): Builder => $narrow($query->join('appointments', 'appointments.id', '=', 'payments.payable_id')
            ->where('payments.payable_type', 'APPOINTMENT'));

        $captured = $payments(DB::table('payments'))
            ->where('payments.paid_at', '>=', $start)->where('payments.paid_at', '<', $end)
            ->selectRaw('payments.currency, count(*) AS total, sum(payments.amount) AS amount')
            ->groupBy('payments.currency')->orderBy('payments.currency')->get();

        $refunds = $payments(DB::table('refunds')->join('payments', 'payments.id', '=', 'refunds.payment_id'))
            ->where('refunds.created_at', '>=', $start)->where('refunds.created_at', '<', $end)
            ->selectRaw('refunds.status, refunds.currency, count(*) AS total, sum(refunds.amount) AS amount')
            ->groupBy('refunds.status', 'refunds.currency')->orderBy('refunds.status')->orderBy('refunds.currency')->get();

        // D-10g: what the provider's statement shows and the books do not. The same rule as Refund::outsideBooks(), in SQL.
        $returns = 'bit_count(refunds.returns_seen::bit(32))';
        $rows = $payments(DB::table('refunds')->join('payments', 'payments.id', '=', 'refunds.payment_id'))
            ->where('refunds.created_at', '>=', $start)->where('refunds.created_at', '<', $end)
            ->where(fn (Builder $q) => $q->whereNotNull('refunds.handled_outside_at')->orWhere('refunds.review_reason', 'RETURNED_TWICE')
                ->orWhere(fn (Builder $z) => $z->where('refunds.amount', 0)->whereNotNull('refunds.reported_amount')))
            ->selectRaw("CASE WHEN refunds.amount = 0 THEN COALESCE(refunds.handled_currency, refunds.reported_currency) ELSE refunds.currency END AS currency,
                CASE WHEN refunds.amount = 0 THEN COALESCE(refunds.handled_amount, refunds.reported_amount)
                    WHEN {$returns} > 1 THEN refunds.amount * ({$returns} - 1)
                    WHEN refunds.review_reason = 'RETURNED_TWICE' AND refunds.returns_seen = 0 AND refunds.returns_pending = 0 THEN refunds.amount END AS amount");
        $outside = DB::query()->fromSub($rows, 'o')->whereNotNull('o.amount')
            ->selectRaw('o.currency, count(*) AS total, sum(o.amount) AS amount')->groupBy('o.currency')->orderBy('o.currency')->get();

        return [
            'captured' => array_values($captured->map(fn (stdClass $r) => [
                'currency' => (string) $r->currency, 'count' => (int) $r->total, 'amount' => (int) $r->amount,
                'formatted' => Money::of((int) $r->amount, (string) $r->currency)->format(),
            ])->all()),
            'refunds' => array_values($refunds->map(fn (stdClass $r) => [
                'status' => (string) $r->status, 'currency' => (string) $r->currency, 'count' => (int) $r->total, 'amount' => (int) $r->amount,
                'formatted' => Money::of((int) $r->amount, (string) $r->currency)->format(),
            ])->all()),
            'outside_books' => array_values($outside->map(fn (stdClass $r) => [
                'currency' => (string) $r->currency, 'count' => (int) $r->total, 'amount' => (int) $r->amount,
                // The provider may have named no usable currency; then there is nothing to format with.
                'formatted' => preg_match('/^[A-Z]{3}$/', (string) $r->currency) === 1 ? Money::of((int) $r->amount, (string) $r->currency)->format() : null,
            ])->all()),
        ];
    }
}
