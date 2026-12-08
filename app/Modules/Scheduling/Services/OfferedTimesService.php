<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Scheduling\Contracts\OfferedTimes;
use App\Modules\Scheduling\Slots\AvailabilityInputs;
use App\Modules\Scheduling\Slots\GeneratedSlot;
use App\Modules\Scheduling\Slots\SlotGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class OfferedTimesService implements OfferedTimes
{
    public function __construct(private readonly AvailabilityInputs $inputs, private readonly SlotGenerator $generator) {}

    public function offers(string $doctorProfileId, string $serviceModeId, ?string $clinicLocationId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $timezone): bool
    {
        // The same overlap ScheduleExceptions flags by. Needed on its own: special hours can still offer a time a holiday block covers.
        $blocked = DB::table('doctor_schedule_exceptions')->where('doctor_profile_id', $doctorProfileId)->where('status', 'ACTIVE')->where('effect', 'BLOCK')
            ->where(fn ($q) => $q->whereNull('clinic_location_id')->when($clinicLocationId !== null, fn ($w) => $w->orWhere('clinic_location_id', $clinicLocationId)))
            ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();
        if ($blocked) {
            return false;
        }
        $date = $startsAt->setTimezone($timezone)->toDateString();
        $in = $this->inputs->load($doctorProfileId, $date, $date);

        return array_filter($this->generator->generate($date, $date, $in['shifts'], $in['hours'], $in['holidays'], $in['exceptions']),
            fn (GeneratedSlot $s) => $s->kind === 'APPOINTMENT' && $s->modeId === $serviceModeId && $s->locationId === $clinicLocationId
                && $s->startsAt === $startsAt->getTimestamp() && $s->endsAt === $endsAt->getTimestamp()) !== [];
    }
}
