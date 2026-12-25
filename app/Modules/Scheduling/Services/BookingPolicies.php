<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Scheduling\Exceptions\BookingPolicyConflict;
use App\Modules\Scheduling\Models\DoctorServiceMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The booking settings a clinic writes on its own `scheduling_policies` rows, CLINIC_LOCATION and SERVICE_MODE only (booking-fees-design.md
 * sections 6 to 8). A row is never edited: a change ends it and adds a new one, and the version is the number of rows of that scope. The
 * new row keeps every other value of the old one, so what `SchedulingPolicies::resolve()` gives bookings does not change: a clinic's
 * cancellation hours are written to `booking_cancellation_hours`, which resolve() does not read. Bookings keep the values copied onto them.
 *
 * @phpstan-import-type Settings from SchedulingPolicies
 *
 * @phpstan-type Current array{scope_type: string, scope_id: string, clinic_location_id: string, version: int, effective_from: string|null, settings: Settings, planned?: array{from: string, settings: Settings}}
 */
final class BookingPolicies
{
    public function __construct(private readonly RecordsAudit $audit, private readonly SchedulingPolicies $policies) {}

    /**
     * The settings a booking of this scope would get, saved or with unsaved ones in place of the scope's own. Reads only. The caller has
     * checked that the scope belongs to this clinic and that the actor may manage it.
     *
     * @param  'CLINIC_LOCATION'|'SERVICE_MODE'  $scopeType
     * @param  array<string, mixed>|null  $proposed
     * @return Settings
     */
    public function rulesOf(string $scopeType, string $scopeId, string $locationId, ?array $proposed): array
    {
        $mode = $scopeType === 'SERVICE_MODE' ? $scopeId : null;
        $doctor = $mode === null ? null : (string) DoctorServiceMode::whereKey($mode)->value('doctor_profile_id');

        return $this->policies->bookingRulesOf($scopeType, $doctor, $locationId, $mode, $proposed);
    }

    /**
     * The settings in force now: every location, set or not, then each service mode in use that has a row. A change that starts later is
     * named beside them in `planned` (the newest one, if several). One query for both.
     *
     * @param  list<string>  $locationIds
     * @return list<Current>
     */
    public function current(array $locationIds): array
    {
        $modes = $this->modes($locationIds, activeOnly: true);
        $now = CarbonImmutable::now();
        /** @var list<stdClass> $rows */
        $rows = $this->scoped($locationIds, array_keys($modes))
            ->selectRaw('DISTINCT ON (scope_type, scope_id, later) *, count(*) OVER (PARTITION BY scope_type, scope_id) AS version')
            // Later: not due yet, and not merely a save dated a few seconds ahead of the moment it was made (review book12 N-2).
            ->selectRaw("effective_from > ? AND effective_from > COALESCE(created_at, '-infinity') + INTERVAL '1 minute' AS later", [$now])
            ->orderBy('scope_type')->orderBy('scope_id')->orderBy('later')
            // A row that has ended does not hide an older one still in force (review book5 A-1); every row still counts for the version.
            ->orderByRaw('(effective_until IS NOT NULL AND effective_until <= ?)', [$now])
            ->orderByDesc('effective_from')->get()->all();
        $inForce = $planned = [];
        foreach ($rows as $row) {
            if ($row->later) {
                $planned[$row->scope_type][$row->scope_id] = $row;
            } else {
                $inForce[$row->scope_type][$row->scope_id] = $row;
            }
        }

        $current = [];
        foreach ($locationIds as $id) {
            $current[] = $this->view('CLINIC_LOCATION', $id, $id, $inForce['CLINIC_LOCATION'][$id] ?? null, $planned['CLINIC_LOCATION'][$id] ?? null);
        }
        foreach (array_keys(($inForce['SERVICE_MODE'] ?? []) + ($planned['SERVICE_MODE'] ?? [])) as $id) {
            $current[] = $this->view('SERVICE_MODE', (string) $id, $modes[$id], $inForce['SERVICE_MODE'][$id] ?? null, $planned['SERVICE_MODE'][$id] ?? null);
        }

        return $current;
    }

    /**
     * Every version of these scopes, newest first, with the settings each one changed.
     *
     * @param  list<string>  $locationIds
     * @return LengthAwarePaginator<covariant (int|string), covariant mixed>
     */
    public function history(array $locationIds, int $perPage): LengthAwarePaginator
    {
        $modes = $this->modes($locationIds);
        $window = 'OVER (PARTITION BY p.scope_type, p.scope_id ORDER BY p.effective_from)';
        $versions = $this->scoped($locationIds, array_keys($modes), 'scheduling_policies as p')
            ->selectRaw("p.*, row_number() {$window} AS version, lag(to_jsonb(p)) {$window} AS previous");

        return DB::query()->fromSub($versions, 'versions')->orderByDesc('effective_from')->orderBy('id')->paginate($perPage)
            ->through(function (stdClass $row) use ($modes): array {
                $settings = SchedulingPolicies::settings([$row]);
                $before = SchedulingPolicies::settings($row->previous === null ? [] : [(object) json_decode((string) $row->previous, true)]);

                return [
                    'scope_type' => $row->scope_type, 'scope_id' => $row->scope_id,
                    'clinic_location_id' => $row->scope_type === 'SERVICE_MODE' ? $modes[$row->scope_id] : $row->scope_id,
                    'version' => (int) $row->version,
                    'effective_from' => $this->iso($row->effective_from),
                    'effective_until' => $row->effective_until === null ? null : $this->iso($row->effective_until),
                    'changed_by' => $row->created_by,
                    'changed' => $this->changed($before, $settings),
                    'settings' => $settings,
                ];
            });
    }

    /**
     * Saves the settings of one scope. The caller has checked that the scope belongs to this clinic and that the actor may change it.
     *
     * @param  'CLINIC_LOCATION'|'SERVICE_MODE'  $scopeType
     * @param  array<string, mixed>  $sent  the settings by name; one not given is not set
     * @return Current
     *
     * @throws BookingPolicyConflict the version is not the current one
     */
    public function write(string $scopeType, string $scopeId, int $expectedVersion, array $sent, string $clinicId, string $actorId): array
    {
        $location = $scopeType === 'CLINIC_LOCATION' ? $scopeId : (string) DoctorServiceMode::whereKey($scopeId)->value('clinic_location_id');
        $new = array_replace(SchedulingPolicies::settings([]), $sent);

        return DB::transaction(function () use ($scopeType, $scopeId, $location, $expectedVersion, $new, $clinicId, $actorId): array {
            // The first version of a scope has no row to lock, so the scope itself is locked.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["booking-policy:{$scopeId}"]);
            $rows = DB::table('scheduling_policies')->where('scope_type', $scopeType)->where('scope_id', $scopeId);
            $version = $rows->count();
            if ($version !== $expectedVersion) {
                throw BookingPolicyConflict::staleVersion($version);
            }
            $latest = (clone $rows)->orderByDesc('effective_from')->first();
            // The newest row that has not ended, which is what bookings read; an ended one on top of it does not count (review book5 A-1).
            $inForce = (clone $rows)->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', CarbonImmutable::now()))
                ->orderByDesc('effective_from')->first();
            $this->refuseRowsSetByHand($latest, $inForce);
            $before = SchedulingPolicies::settings($inForce === null ? [] : [$inForce]);
            // The hours go with a DEADLINE rule only. Left out, they stay the row's; the request lets them be sent only while the switch is on.
            $deadline = $new['cancellation_rule'] === 'DEADLINE';
            $clinicHours = $deadline ? ($new['free_cancellation_hours'] ?? $inForce?->booking_cancellation_hours) : null;
            $hours = $deadline ? ($clinicHours ?? $inForce?->free_cancellation_hours) : null;
            $new['free_cancellation_hours'] = $hours === null ? null : (int) $hours;
            if ($new === $before) {
                return $this->view($scopeType, $scopeId, $location, $inForce === null ? null : (object) [...(array) $inForce, 'version' => $version]);
            }
            // The database requires the hours on the same row.
            if ($deadline && $hours === null) {
                throw ValidationException::withMessages(['cancellation_rule' => ['A cancellation deadline needs a number of hours.']]);
            }

            // Timestamps are whole seconds: two versions of one second would collide.
            $from = CarbonImmutable::now()->startOfSecond();
            if ($latest !== null) {
                $from = $from->max(CarbonImmutable::parse($latest->effective_from)->addSecond())->utc();
            }
            if ($inForce !== null) {
                DB::table('scheduling_policies')->where('id', $inForce->id)->update(['effective_until' => $from]);
            }
            $row = [
                ...($inForce === null ? [] : (array) $inForce),
                ...array_diff_key($new, ['free_cancellation_hours' => null]),
                'booking_cancellation_hours' => $clinicHours,
                'desk_methods' => $new['desk_methods'] === null ? null : '{'.implode(',', $new['desk_methods']).'}',
                'id' => (string) Str::uuid7(), 'scope_type' => $scopeType, 'scope_id' => $scopeId,
                'effective_from' => $from, 'effective_until' => null, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table('scheduling_policies')->insert($row);

            $changes = ['scope_type' => $scopeType, 'scope_id' => $scopeId, 'version' => $version + 1];
            foreach ($this->changed($before, $new) as $setting) {
                $changes[$setting] = [$before[$setting], $new[$setting]];
            }
            $this->audit->record('booking_policy.changed', 'scheduling_policy', $row['id'], $changes, clinicId: $clinicId);

            return $this->view($scopeType, $scopeId, $location, (object) [...$row, 'version' => $version + 1]);
        });
    }

    /** The clinic location a service mode that is in use belongs to; null when there is none (online, ended or unknown). */
    public function locationOfMode(string $serviceModeId): ?string
    {
        return DoctorServiceMode::whereKey($serviceModeId)->where('status', 'ACTIVE')->value('clinic_location_id');
    }

    /** Whether the location is one of this clinic's. */
    public function isClinicLocation(string $locationId, string $clinicId): bool
    {
        return ClinicLocation::whereKey($locationId)->where('clinic_id', $clinicId)->exists();
    }

    /**
     * This API adds rows with no end that start now, or a few seconds ahead when saves follow each other within a second. A row with an end
     * date, or one planned for later, was set by hand: a new version would make a temporary value permanent, or wait for the planned one.
     *
     * @throws ValidationException
     */
    private function refuseRowsSetByHand(?stdClass $latest, ?stdClass $inForce): void
    {
        $why = match (true) {
            $latest !== null && CarbonImmutable::parse($latest->effective_from)->gt($this->plannedAfter(CarbonImmutable::now())) => 'a change planned for later',
            $inForce !== null && $inForce->effective_until !== null => 'a temporary change with an end date',
            default => null,
        };
        if ($why !== null) {
            throw ValidationException::withMessages(['scope_id' => ["This cannot be saved yet because {$why} was set up outside this screen."]]);
        }
    }

    /**
     * A row that starts after this was planned for later. Saves that follow each other within a second are dated a few seconds ahead, and
     * those count as in force.
     */
    private function plannedAfter(CarbonImmutable $now): CarbonImmutable
    {
        return $now->addMinute();
    }

    /**
     * @param  list<string>  $locationIds
     * @return array<string, string> service mode id => its location; ended modes too unless $activeOnly (their history stays)
     */
    private function modes(array $locationIds, bool $activeOnly = false): array
    {
        return DoctorServiceMode::whereIn('clinic_location_id', $locationIds)->when($activeOnly, fn ($q) => $q->where('status', 'ACTIVE'))
            ->pluck('clinic_location_id', 'id')->all();
    }

    /**
     * @param  list<string>  $locationIds
     * @param  list<string>  $modeIds
     */
    private function scoped(array $locationIds, array $modeIds, string $table = 'scheduling_policies'): Builder
    {
        return DB::table($table)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('scope_type', 'CLINIC_LOCATION')->whereIn('scope_id', $locationIds))
            ->orWhere(fn (Builder $q) => $q->where('scope_type', 'SERVICE_MODE')->whereIn('scope_id', $modeIds)));
    }

    private function inForce(?stdClass $row): ?stdClass
    {
        return $row === null || ($row->effective_until !== null && CarbonImmutable::parse($row->effective_until)->isPast()) ? null : $row;
    }

    /** @return Current */
    private function view(string $scopeType, string $scopeId, string $locationId, ?stdClass $row, ?stdClass $later = null): array
    {
        $inForce = $this->inForce($row);
        $view = [
            'scope_type' => $scopeType, 'scope_id' => $scopeId, 'clinic_location_id' => $locationId,
            // Every row of the scope counts, whichever of them is shown.
            'version' => (int) ($row->version ?? $later->version ?? 0),
            'effective_from' => $inForce === null ? null : $this->iso($inForce->effective_from),
            'settings' => SchedulingPolicies::settings($inForce === null ? [] : [$inForce]),
        ];
        if ($later !== null) {
            $view['planned'] = ['from' => $this->iso($later->effective_from), 'settings' => SchedulingPolicies::settings([$later])];
        }

        return $view;
    }

    private function iso(mixed $timestamp): string
    {
        return CarbonImmutable::parse($timestamp)->utc()->toIso8601String();
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    private function changed(array $before, array $after): array
    {
        return array_values(array_filter(array_keys($after), fn (string $name) => $before[$name] !== $after[$name]));
    }
}
