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
     *   money: array{captured: list<array{currency: string, count: int, amount: int, formatted: string}>, refunds: list<array{status: string, currency: string, count: int, amount: int, formatted: string}>}|null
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
            'money' => $money ? $this->money($narrow, $start, $end) : null,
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
     * @param  callable(Builder): Builder  $narrow
     * @return array{captured: list<array{currency: string, count: int, amount: int, formatted: string}>, refunds: list<array{status: string, currency: string, count: int, amount: int, formatted: string}>}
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

        return [
            'captured' => array_values($captured->map(fn (stdClass $r) => [
                'currency' => (string) $r->currency, 'count' => (int) $r->total, 'amount' => (int) $r->amount,
                'formatted' => Money::of((int) $r->amount, (string) $r->currency)->format(),
            ])->all()),
            'refunds' => array_values($refunds->map(fn (stdClass $r) => [
                'status' => (string) $r->status, 'currency' => (string) $r->currency, 'count' => (int) $r->total, 'amount' => (int) $r->amount,
                'formatted' => Money::of((int) $r->amount, (string) $r->currency)->format(),
            ])->all()),
        ];
    }
}
