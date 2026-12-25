<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Scheduling\Contracts\BookableSlots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Public availability reads (increment 4.6). Reads the projection only and
 * never generates slots; applies the booking policy (notice, same day,
 * advance limit) per service mode. Advisory: holds revalidate (§11.6).
 *
 * @phpstan-type AvailabilitySlot array{slot_id: string, starts_at: string, ends_at: string, local_date: string, timezone: string, clinic_location_id: string|null, doctor_service_id: string, service_name: string, consultation_type: string, doctor_service_mode_id: string}
 */
final class AvailabilityReader
{
    public const MAX_DAYS = 31;

    public function __construct(private readonly SchedulingPolicies $policies, private readonly Settings $settings, private readonly AnswerDeadlines $deadlines) {}

    /**
     * @param  array{from?: string, to?: string, clinic_location_id?: string, doctor_service_id?: string, consultation_type?: string}  $filters
     * @return list<AvailabilitySlot>
     */
    public function forDoctor(string $doctorId, array $filters): array
    {
        $today = CarbonImmutable::now((string) config('mediconnect.timezone'))->toDateString();
        $from = max($filters['from'] ?? $today, $today);
        $to = $filters['to'] ?? CarbonImmutable::parse($from)->addDays(13)->toDateString();
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS - 1) {
            throw ValidationException::withMessages(['to' => ['Ask for at most '.self::MAX_DAYS.' days at a time.']]);
        }

        // 'shape' keys the cache to this payload, so entries cached before doctor_service_mode_id existed are never read.
        return AvailabilityCache::remember($doctorId, ['from' => $from, 'to' => $to, 'filters' => $filters, 'shape' => 2], fn () => $this->load($doctorId, $from, $to, $filters));
    }

    /**
     * Bookable times from the projection with the booking policy applied, uncached.
     * Also behind the AvailabilitySummaries contract used by search (4.8).
     *
     * @param  array{clinic_location_id?: string, doctor_service_id?: string, consultation_type?: string}  $filters
     * @return list<AvailabilitySlot>
     */
    public function load(string $doctorId, string $from, string $to, array $filters = []): array
    {
        $tz = (string) config('mediconnect.timezone');
        $today = CarbonImmutable::now($tz)->toDateString();
        $rows = DB::table('doctor_availability_slots as a')
            ->join('doctor_service_modes as m', 'm.id', '=', 'a.doctor_service_mode_id')
            ->join('doctor_services as ds', 'ds.id', '=', 'm.doctor_service_id')
            ->leftJoin('clinic_locations as l', 'l.id', '=', 'a.clinic_location_id')
            ->where('a.doctor_profile_id', $doctorId)->where('a.slot_kind', 'APPOINTMENT')->where('a.status', 'OPEN')
            ->where('m.status', 'ACTIVE')->where('ds.status', 'ACTIVE')
            ->whereBetween('a.local_date', [$from, $to])
            ->when($filters['clinic_location_id'] ?? null, fn ($q, $id) => $q->where('a.clinic_location_id', $id))
            ->when($filters['doctor_service_id'] ?? null, fn ($q, $id) => $q->where('ds.id', $id))
            ->when($filters['consultation_type'] ?? null, fn ($q, $type) => $q->where('m.consultation_type', $type))
            ->orderBy('a.starts_at')->limit(2000)
            ->get(['a.id', 'a.starts_at', 'a.ends_at', 'a.local_date', 'a.clinic_location_id', 'a.doctor_service_mode_id', 'ds.id as doctor_service_id', 'ds.name as service_name', 'm.consultation_type', 'l.timezone']);

        $now = CarbonImmutable::now();
        $policyFor = [];
        $out = [];
        foreach ($rows as $r) {
            $policy = $policyFor[$r->doctor_service_mode_id] ??= $this->policies->resolve($doctorId, $r->clinic_location_id, (string) $r->doctor_service_mode_id);
            $starts = CarbonImmutable::parse((string) $r->starts_at);
            if ($starts->lt($now->addMinutes((int) $policy['min_booking_notice_minutes']))
                || $starts->gt($now->addDays((int) $policy['max_advance_booking_days']))
                || (! $policy['allow_same_day'] && $r->local_date === $today)) {
                continue;
            }
            $out[] = [
                'slot_id' => (string) $r->id,
                'starts_at' => $starts->toIso8601ZuluString(),
                'ends_at' => CarbonImmutable::parse((string) $r->ends_at)->toIso8601ZuluString(),
                'local_date' => (string) $r->local_date,
                'timezone' => (string) ($r->timezone ?? $tz),
                'clinic_location_id' => $r->clinic_location_id,
                'doctor_service_id' => (string) $r->doctor_service_id,
                'service_name' => (string) $r->service_name,
                'consultation_type' => (string) $r->consultation_type,
                'doctor_service_mode_id' => (string) $r->doctor_service_mode_id,
            ];
        }

        return $this->answerable($doctorId, $out, $now, $policyFor);
    }

    /**
     * Without the times a clinic that approves by hand could not be given its open hour to answer (HAG-169): they cannot be booked there.
     * Only while the booking settings are on. One policy read per service mode and one of the opening hours, none per slot.
     *
     * @param  list<AvailabilitySlot>  $slots
     * @param  array<string, array<string, mixed>>  $policyFor  by service mode id
     * @return list<AvailabilitySlot>
     */
    private function answerable(string $doctorId, array $slots, CarbonImmutable $now, array $policyFor): array
    {
        if ($slots === [] || $this->settings->get(BookableSlots::SWITCH) !== true) {
            return $slots;
        }
        $manual = [];
        $until = $now;
        foreach ($slots as $slot) {
            $mode = $slot['doctor_service_mode_id'];
            $location = $slot['clinic_location_id'];
            // '' for an online visit, which has no opening hours: every hour counts.
            $manual[$mode] ??= $this->policies->bookingPolicy($doctorId, $location, $mode)->rules['approval_mode'] === 'MANUAL' ? (string) $location : false;
            if ($manual[$mode] !== false) {
                $until = $until->max(CarbonImmutable::parse($slot['starts_at']));
            }
        }
        if (array_filter($manual, 'is_string') === []) {
            return $slots;
        }
        $opened = $this->deadlines->openedFor($doctorId, array_values(array_unique(array_filter($manual))), $now, $until);
        $opened[''] = $now->addMinutes(AnswerDeadlines::OPEN_MINUTES);

        return array_values(array_filter($slots, function (array $slot) use ($manual, $opened, $policyFor) {
            $mode = $slot['doctor_service_mode_id'];
            $location = $manual[$mode] ?? false;
            if ($location === false) {
                return true;
            }
            $at = $opened[$location] ?? null;

            return $at !== null && $at->lte(CarbonImmutable::parse($slot['starts_at'])->subMinutes((int) $policyFor[$mode]['min_booking_notice_minutes']));
        }));
    }
}
