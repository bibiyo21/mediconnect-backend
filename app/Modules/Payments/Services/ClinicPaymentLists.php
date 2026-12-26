<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\ClinicVisitRow;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Models\Clinic;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the clinic payments (7C-2): the records, the visits still to record and what each clinic owes. A caller with
 * `payments.view` at scope G sees every clinic; a member whose clinic role holds it sees only the locations of that membership; anyone
 * else (a doctor or patient holding it at scope SD or O) is refused. What a clinic owes is derived from the ledger, never stored, and is
 * money not yet received.
 */
final class ClinicPaymentLists
{
    private const PERMISSION = 'payments.view';

    public function __construct(
        private readonly ClinicAccess $clinics,
        private readonly PayableAppointments $appointments,
        private readonly RecordsAudit $audit,
    ) {}

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function records(User $user, string $view, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $locations = $this->scope($user);
        $result = match ($view) {
            'missing' => $this->missing($locations, $clinicId, $start, $end, $page, $perPage),
            'balance_due' => $this->balanceDue($locations, $clinicId, $start, $end, $page, $perPage),
            default => $this->recorded($view === 'voided', $locations, $clinicId, $start, $end, $page, $perPage),
        };
        $this->viewed(['list' => 'records', 'view' => $view], $locations, $clinicId, count($result->items()));

        return $result;
    }

    /**
     * Lawful discounts, live and voided, newest first (booking fees increment 14).
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function discounts(User $user, ?string $clinicId, int $page, int $perPage): LengthAwarePaginator
    {
        $locations = $this->scope($user);
        $rows = DB::table('clinic_discounts')
            ->when($locations !== null, fn (Builder $q) => $q->whereIn('clinic_location_id', $locations ?? []))
            ->when($clinicId !== null, fn (Builder $q) => $q->where('clinic_id', $clinicId))
            ->orderByDesc('recorded_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $visits = $this->appointments->visitRows(array_values(array_map(fn (\stdClass $r) => (string) $r->appointment_id, $rows->items())));
        $items = $this->describe(array_map(fn (\stdClass $r) => [$visits[$r->appointment_id], $r], $rows->items()));
        $this->viewed(['list' => 'discounts'], $locations, $clinicId, count($items));

        return new LengthAwarePaginator($items, $rows->total(), $perPage, $page);
    }

    /** @return LengthAwarePaginator<int, array{clinic: array{id: string, name: string}, currency: string, commission_owed: int}> */
    public function balances(User $user, ?string $clinicId, int $page, int $perPage): LengthAwarePaginator
    {
        $locations = $this->scope($user);
        $query = DB::table('financial_ledger as l')
            ->join('payment_transactions as t', 't.id', '=', 'l.payment_transaction_id')
            ->leftJoin('clinic_payments as p', 'p.id', '=', 't.clinic_payment_id')
            ->where('l.account_type', 'COMMISSION_RECEIVABLE')
            ->where('l.account_owner_type', 'CLINIC') // lets the ledger's owner index apply
            ->when($clinicId !== null, fn (Builder $q) => $q->where('l.account_owner_id', $clinicId))
            ->when($locations !== null, fn (Builder $q) => $q->whereIn('p.clinic_location_id', $locations ?? []))
            ->groupBy('l.account_owner_id', 'l.currency')
            ->havingRaw("sum(CASE l.direction WHEN 'D' THEN l.amount ELSE -l.amount END) <> 0")
            ->selectRaw("l.account_owner_id AS clinic_id, l.currency, sum(CASE l.direction WHEN 'D' THEN l.amount ELSE -l.amount END)::bigint AS owed")
            ->orderByDesc('owed')->orderBy('clinic_id')->orderBy('l.currency');
        $rows = $query->paginate($perPage, ['*'], 'page', $page);
        $names = Clinic::query()->withoutGlobalScopes()->whereIn('id', array_map(fn (\stdClass $r) => $r->clinic_id, $rows->items()))->pluck('name', 'id');
        $items = array_map(fn (\stdClass $r) => [
            'clinic' => ['id' => (string) $r->clinic_id, 'name' => (string) $names->get($r->clinic_id)],
            'currency' => (string) $r->currency,
            'commission_owed' => (int) $r->owed,
        ], $rows->items());
        $this->viewed(['list' => 'balances'], $locations, $clinicId, count($items));

        return new LengthAwarePaginator($items, $rows->total(), $perPage, $page);
    }

    /**
     * @return list<string>|null null for every location (scope G)
     */
    private function scope(User $user): ?array
    {
        if ($this->clinics->holdsGlobally($user, self::PERMISSION)) {
            return null;
        }
        $locations = $this->clinics->memberLocationIds($user, self::PERMISSION);
        abort_if($locations === [], 403, 'You have no clinic whose payments you may see.');

        return $locations;
    }

    /**
     * @param  list<string>|null  $locations
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function recorded(bool $voided, ?array $locations, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $column = $voided ? 'voided_at' : 'recorded_at';
        $rows = DB::table('clinic_payments')
            ->when($voided, fn (Builder $q) => $q->whereNotNull('voided_at'), fn (Builder $q) => $q->whereNull('voided_at'))
            ->when($locations !== null, fn (Builder $q) => $q->whereIn('clinic_location_id', $locations ?? []))
            ->when($clinicId !== null, fn (Builder $q) => $q->where('clinic_id', $clinicId))
            ->when($start !== null, fn (Builder $q) => $q->where($column, '>=', $start))
            ->when($end !== null, fn (Builder $q) => $q->where($column, '<', $end))
            ->orderByDesc($column)->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $visits = $this->appointments->visitRows(array_values(array_map(fn (\stdClass $r) => (string) $r->appointment_id, $rows->items())));
        foreach ($rows->items() as $row) {
            $row->shows_commission = true; // everyone who reaches these lists holds payments.view on the row's location
        }

        return new LengthAwarePaginator(
            $this->describe(array_map(fn (\stdClass $r) => [$visits[$r->appointment_id], $r], $rows->items())),
            $rows->total(), $perPage, $page,
        );
    }

    /**
     * @param  list<string>|null  $locations
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function missing(?array $locations, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $recorded = DB::table('clinic_payments')->whereNull('voided_at')->select('appointment_id');
        $rows = $this->appointments->unrecordedClinicVisits($recorded, $locations, $clinicId, $start, $end, $page, $perPage);

        return new LengthAwarePaginator($this->describe(array_map(fn (ClinicVisitRow $v) => [$v, null], $rows->items())), $rows->total(), $perPage, $page);
    }

    /**
     * Self-pay visits with money still to be collected at the clinic (booking fees increment 13).
     *
     * @param  list<string>|null  $locations
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function balanceDue(?array $locations, ?string $clinicId, ?CarbonImmutable $start, ?CarbonImmutable $end, int $page, int $perPage): LengthAwarePaginator
    {
        $records = DB::table('clinic_payments')->where('kind', 'SELF_PAY')->whereNull('voided_at')->selectRaw('appointment_id, amount_collected AS collected, 0 AS discounted')
            ->unionAll(DB::table('clinic_discounts')->whereNull('voided_at')->selectRaw('appointment_id, 0, amount'));
        $collected = DB::query()->fromSub($records, 'records')->groupBy('appointment_id')
            ->selectRaw('appointment_id, sum(collected)::bigint AS collected, sum(discounted)::bigint AS discounted');
        $rows = $this->appointments->unpaidDeskVisits($collected, $locations, $clinicId, $start, $end, $page, $perPage);

        return new LengthAwarePaginator($this->describe(array_map(fn (ClinicVisitRow $v) => [$v, null], $rows->items())), $rows->total(), $perPage, $page);
    }

    /**
     * Adds the clinic, location and doctor names, in one query each.
     *
     * @param  array<int, array{0: ClinicVisitRow, 1: \stdClass|null}>  $rows
     * @return list<array<string, mixed>>
     */
    private function describe(array $rows): array
    {
        $locations = ClinicLocation::query()->withoutGlobalScopes()->whereIn('id', array_map(fn (array $r) => $r[0]->clinicLocationId, $rows))->get(['id', 'clinic_id', 'name'])->keyBy('id');
        $clinics = Clinic::query()->withoutGlobalScopes()->whereIn('id', $locations->pluck('clinic_id'))->pluck('name', 'id');
        $doctors = DoctorProfile::query()->withoutGlobalScopes()->whereIn('id', array_map(fn (array $r) => $r[0]->doctorProfileId, $rows))->pluck('display_name', 'id');

        return array_values(array_map(function (array $row) use ($locations, $clinics, $doctors) {
            [$visit, $payment] = $row;
            $location = $locations->get($visit->clinicLocationId);
            $clinicId = (string) $location?->getAttribute('clinic_id');

            return [
                'visit' => $visit,
                'payment' => $payment,
                'clinic' => ['id' => $clinicId, 'name' => (string) $clinics->get($clinicId)],
                'location' => ['id' => (string) $visit->clinicLocationId, 'name' => (string) $location?->getAttribute('name')],
                'doctor' => ['id' => $visit->doctorProfileId, 'display_name' => (string) $doctors->get($visit->doctorProfileId)],
            ];
        }, $rows));
    }

    /**
     * @param  array<string, string>  $what
     * @param  list<string>|null  $locations
     */
    private function viewed(array $what, ?array $locations, ?string $clinicId, int $count): void
    {
        $this->audit->record('clinic_payments.viewed', 'clinic_payment', null, [
            ...$what, 'scope' => $locations === null ? 'GLOBAL' : 'CLINIC', 'location_ids' => $locations, 'clinic_id' => $clinicId, 'count' => $count,
        ], accessEvent: true, clinicId: $clinicId);
    }
}
