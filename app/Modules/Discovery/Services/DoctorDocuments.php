<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Accreditation\DTOs\AcceptedHmo;
use App\Modules\Clinics\Models\DoctorClinicAssignment;
use App\Modules\Doctors\Models\DoctorProfile;
use App\Modules\Doctors\Models\DoctorService;
use App\Modules\Doctors\Models\DoctorSpecialty;
use App\Modules\Scheduling\Contracts\AvailabilitySummaries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds a doctor's search documents from PostgreSQL (architecture.md §12.2):
 * one per active practice location, one for online services, or a single
 * profile document when the doctor has neither. Only ACTIVE doctors get any
 * documents. Only public data: never licence numbers, documents or contacts.
 */
final class DoctorDocuments
{
    public function __construct(private readonly AvailabilitySummaries $availability, private readonly HmoEligibility $hmos) {}

    /** @return list<array<string, mixed>> */
    public function forDoctor(string $doctorId): array
    {
        /** @var DoctorProfile|null $doctor */
        $doctor = DoctorProfile::with(['specialties.specialty', 'specialties.subspecialty', 'activeAssignments.location.clinic'])
            ->where('onboarding_status', 'ACTIVE')->find($doctorId);
        if ($doctor === null) {
            return [];
        }

        $confirmed = $doctor->specialties->filter(fn (DoctorSpecialty $s) => $s->isConfirmed());
        $services = DoctorService::where('doctor_profile_id', $doctor->id)->where('status', 'ACTIVE')->get();
        $base = [
            'doctor_id' => $doctor->id,
            'display_name' => $doctor->display_name,
            'professional_title' => $doctor->professional_title,
            'specialties' => $confirmed->map(fn (DoctorSpecialty $s) => $s->specialty->name)->unique()->values()->all(),
            'specialty_ids' => $confirmed->pluck('specialty_id')->unique()->values()->all(),
            'subspecialties' => $confirmed->map(fn (DoctorSpecialty $s) => $s->subspecialty?->name)->filter()->unique()->values()->all(),
            'subspecialty_ids' => $confirmed->pluck('subspecialty_id')->filter()->unique()->values()->all(),
            'languages' => DB::table('doctor_languages')->where('doctor_profile_id', $doctor->id)->orderBy('language_code')->pluck('language_code')->all(),
            'gender' => $doctor->gender,
            'years_experience' => $doctor->years_experience,
            'is_verified' => $doctor->license_verification_status === 'VERIFIED',
            'profile_completeness' => $doctor->profile_completeness,
            'rating' => null,
            'review_count' => 0,
            'rank_score' => RankScore::of($doctor->profile_completeness, null, 0),
            'updated_at' => now()->getTimestamp(),
        ];

        $open = $this->availability->openStartTimes($doctor->id, (int) config('search.availability_days', 30));
        $days = $this->hmoDays();
        $accepted = $this->hmos->acceptedBy($doctor->id, $days[0], $days[count($days) - 1]);
        $documents = [];
        $locations = $doctor->activeAssignments->filter(fn (DoctorClinicAssignment $a) => $a->location->status === 'ACTIVE' && $a->location->clinic?->status === 'ACTIVE');
        foreach ($locations as $a) {
            $here = $services->where('clinic_location_id', $a->clinic_location_id);
            $l = $a->location;
            $documents[] = self::clean([
                'id' => $doctor->id.':'.$l->id,
                ...$base,
                'services' => $here->pluck('name')->unique()->values()->all(),
                'clinic_id' => $l->clinic_id,
                'clinic_location_id' => $l->id,
                'clinic_name' => (string) $l->clinic?->name,
                'location_name' => $l->name,
                'hospital_name' => $l->hospital_name,
                'city' => $l->city,
                'province' => $l->province,
                'location' => $l->latitude !== null && $l->longitude !== null ? [(float) $l->latitude, (float) $l->longitude] : null,
                'consultation_modes' => ['IN_PERSON'],
                'hmo_keys' => self::hmoKeys($accepted, $days, 'IN_PERSON', $a->clinic_location_id),
                'fee_min' => $here->min('fee_amount'),
                'fee_max' => $here->max('fee_amount'),
                ...self::availability($open[$l->id] ?? [], $doctor->profile_completeness),
            ]);
        }

        $online = $services->whereNull('clinic_location_id');
        if ($online->isNotEmpty()) {
            $documents[] = self::clean([
                'id' => $doctor->id.':online',
                ...$base,
                'services' => $online->pluck('name')->unique()->values()->all(),
                'consultation_modes' => ['ONLINE'],
                'hmo_keys' => self::hmoKeys($accepted, $days, 'ONLINE', null),
                'fee_min' => $online->min('fee_amount'),
                'fee_max' => $online->max('fee_amount'),
                ...self::availability($open['online'] ?? [], $doctor->profile_completeness),
            ]);
        }

        if ($documents === []) {
            $documents[] = self::clean(['id' => $doctor->id.':profile', ...$base, 'consultation_modes' => []]);
        }

        return $documents;
    }

    /** @return non-empty-list<string> today and the next days the index vouches for; a nightly rebuild moves them on */
    private function hmoDays(): array
    {
        $today = CarbonImmutable::now((string) config('mediconnect.timezone'));

        return array_map(fn (int $i) => $today->addDays($i)->toDateString(), range(0, 7));
    }

    /**
     * `{hmo_id}:{date}` for every verified, in-date acceptance that applies to this document (D-29). Keyed by date so that a document
     * nobody rebuilt stops matching instead of showing an acceptance that has ended.
     *
     * @param  list<AcceptedHmo>  $accepted
     * @param  list<string>  $days
     * @return list<string>|null
     */
    private static function hmoKeys(array $accepted, array $days, string $type, ?string $locationId): ?array
    {
        $keys = [];
        foreach ($accepted as $a) {
            if ($a->consultationType !== $type || ($type === 'IN_PERSON' && $a->clinicLocationId !== $locationId)) {
                continue;
            }
            foreach ($days as $day) {
                if ($a->effectiveFrom <= $day && ($a->effectiveUntil === null || $a->effectiveUntil >= $day)) {
                    $keys["{$a->hmoId}:{$day}"] = true;
                }
            }
        }

        return $keys === [] ? null : array_keys($keys);
    }

    /**
     * Availability fields for one document (4.8), in Philippine time: the dates
     * and day-and-minute keys of open start times, the next open
     * time, and the rank score with its availability term.
     *
     * @param  list<int>  $starts  unix timestamps, ascending
     * @return array<string, mixed>
     */
    public static function availability(array $starts, int $profileCompleteness): array
    {
        $tz = (string) config('mediconnect.timezone');
        $next = $starts[0] ?? null;
        $fields = ['rank_score' => RankScore::of($profileCompleteness, null, 0, $next === null ? null : max(0, $next - now()->getTimestamp()))];
        if ($next === null) {
            return $fields;
        }
        $dates = $keys = [];
        foreach ($starts as $ts) {
            $local = CarbonImmutable::createFromTimestamp($ts, $tz);
            $minute = $local->hour * 60 + $local->minute;
            $dates[$local->toDateString()] = true;
            $keys[self::slotKey($local->toDateString(), $minute)] = true;
        }

        return [...$fields, 'available_dates' => array_keys($dates), 'available_slot_keys' => array_keys($keys), 'next_available_at' => $next];
    }

    /** Day number of a local date times 1440, plus the minute of day: one integer per local start time. */
    public static function slotKey(string $localDate, int $minute): int
    {
        return intdiv(CarbonImmutable::parse($localDate, 'UTC')->getTimestamp(), 86400) * 1440 + $minute;
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed> without nulls (optional fields are simply absent)
     */
    private static function clean(array $doc): array
    {
        return array_filter($doc, fn ($v) => $v !== null);
    }
}
