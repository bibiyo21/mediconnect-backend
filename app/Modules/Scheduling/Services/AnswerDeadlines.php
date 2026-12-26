<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Scheduling\Slots\HolidayInput;
use App\Modules\Scheduling\Slots\Intervals;
use App\Modules\Scheduling\Slots\SlotGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How long a clinic that approves by hand has to answer (owner, HAG-169): at least OPEN_MINUTES while it is open. "Open" is the location's
 * opening hours in its own time zone, a holiday or closure of the clinic or the location replacing them, less the doctor's clinic closures
 * entered as schedule exceptions (review book9 B-1). A location with no opening hours entered counts every hour as open.
 */
final class AnswerDeadlines
{
    public const OPEN_MINUTES = 60;

    /** Bounds the walk when a location is never open; further ahead than any time can be booked. */
    private const MAX_DAYS = 400;

    public function __construct(private readonly SlotGenerator $generator) {}

    /**
     * For each location, the moment it has been open for OPEN_MINUTES since $from; null when that is after $until. Four queries, however
     * many locations.
     *
     * @param  list<string>  $locationIds
     * @return array<string, CarbonImmutable|null>
     */
    public function openedFor(string $doctorProfileId, array $locationIds, CarbonImmutable $from, CarbonImmutable $until): array
    {
        if ($locationIds === []) {
            return [];
        }
        $locations = DB::table('clinic_locations')->whereIn('id', $locationIds)->get(['id', 'clinic_id', 'timezone']);
        $hours = [];
        foreach (DB::table('clinic_operating_hours')->whereIn('clinic_location_id', $locationIds)->get() as $h) {
            $hours[(string) $h->clinic_location_id][] = ['day' => (int) $h->day_of_week, 'opens' => (string) $h->opens_at, 'closes' => (string) $h->closes_at,
                'from' => $h->effective_from, 'until' => $h->effective_until];
        }
        // The location's own holiday first: openWindows() takes the first of a date. A day each side covers every time zone.
        $holidayRows = DB::table('clinic_holidays')->whereIn('clinic_id', $locations->pluck('clinic_id')->unique()->all())
            ->whereBetween('date', [$from->subDay()->toDateString(), $until->addDay()->toDateString()])
            ->orderByRaw('clinic_location_id IS NULL')->get();
        // A closure or a public holiday, for one location or for every place when none is named. Extra hours lift a public holiday while
        // they last (D-11), only where both name this location: a doctor's online hours never open a clinic (review book13b B-1).
        $exceptions = DB::table('doctor_schedule_exceptions')->where('doctor_profile_id', $doctorProfileId)
            ->where(fn (Builder $q) => $q->where('effect', 'ADD_HOURS')->orWhere(fn (Builder $b) => $b->where('effect', 'BLOCK')->whereIn('exception_type', ['CLINIC_CLOSURE', 'PUBLIC_HOLIDAY'])))
            ->where('status', 'ACTIVE')->where('starts_at', '<', $until)->where('ends_at', '>', $from)
            ->get(['clinic_location_id', 'exception_type', 'effect', 'starts_at', 'ends_at']);
        $span = fn (\stdClass $e): array => [CarbonImmutable::parse($e->starts_at)->getTimestamp(), CarbonImmutable::parse($e->ends_at)->getTimestamp()];

        $out = [];
        foreach ($locations as $location) {
            $id = (string) $location->id;
            $holidays = [];
            foreach ($holidayRows as $h) {
                if ($h->clinic_id === $location->clinic_id && ($h->clinic_location_id === null || $h->clinic_location_id === $id)) {
                    $holidays[] = new HolidayInput($id, (string) $h->date, (bool) $h->is_closed, $h->special_opens_at, $h->special_closes_at);
                }
            }
            $closed = [];
            foreach ($exceptions as $e) {
                if ($e->effect !== 'BLOCK' || ($e->clinic_location_id !== null && $e->clinic_location_id !== $id)) {
                    continue;
                }
                $lifted = $e->exception_type !== 'PUBLIC_HOLIDAY' ? []
                    : array_values($exceptions->filter(fn (\stdClass $x) => $x->effect === 'ADD_HOURS' && $x->clinic_location_id === $id && $e->clinic_location_id === $id)->map($span)->all());
                array_push($closed, ...Intervals::subtract([$span($e)], $lifted));
            }
            $out[$id] = $this->walk($id, (string) ($location->timezone ?? config('mediconnect.timezone')), $hours, $holidays, $closed, $from, $until);
        }

        return $out;
    }

    /**
     * @param  array<string, list<array{day: int, opens: string, closes: string, from: string|null, until: string|null}>>  $hours
     * @param  list<HolidayInput>  $holidays
     * @param  list<array{int, int}>  $closed
     */
    private function walk(string $locationId, string $timezone, array $hours, array $holidays, array $closed, CarbonImmutable $from, CarbonImmutable $until): ?CarbonImmutable
    {
        $closedOn = array_flip(array_map(fn (HolidayInput $h) => $h->date, $holidays));
        $left = self::OPEN_MINUTES * 60;
        $day = $from->setTimezone($timezone)->startOfDay();
        for ($i = 0; $i < self::MAX_DAYS && $day->lt($until); $i++, $day = $day->addDay()) {
            $date = $day->toDateString();
            $windows = ! isset($hours[$locationId]) && ! isset($closedOn[$date])
                ? [[$day->getTimestamp(), $day->addDay()->getTimestamp()]]
                : $this->generator->openWindows($locationId, $date, $day->dayOfWeekIso, $timezone, $hours, $holidays);
            foreach (Intervals::subtract($windows, $closed) as [$opens, $closes]) {
                $opens = max($opens, $from->getTimestamp());
                if ($closes - $opens >= $left) {
                    $at = CarbonImmutable::createFromTimestamp($opens + $left, 'UTC');

                    return $at->lte($until) ? $at : null;
                }
                $left -= max(0, $closes - $opens);
            }
        }

        return null;
    }
}
