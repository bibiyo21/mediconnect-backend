<?php

namespace App\Modules\Consultations\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** config('consultations') as a checked value, read at boot by the provider so an env typo stops the application. */
final class ConsultationsConfig
{
    public function __construct(public readonly int $careAccessDays, public readonly int $joinOpensMinutesBefore = 15, public readonly int $joinClosesMinutesAfter = 30)
    {
        if ($joinOpensMinutesBefore < 0 || $joinOpensMinutesBefore > 120 || $joinClosesMinutesAfter < 0 || $joinClosesMinutesAfter > 240) {
            throw new InvalidArgumentException('Invalid consultations configuration: the join window is out of range.');
        }
        if ($careAccessDays < 1 || $careAccessDays > 365) {
            throw new InvalidArgumentException('Invalid consultations configuration: care_access_days must be 1 to 365.');
        }
    }

    public static function fromConfig(): self
    {
        $days = config('consultations.care_access_days');
        if (! is_int($days) && ! (is_string($days) && ctype_digit($days))) {
            throw new InvalidArgumentException('Invalid consultations configuration: care_access_days must be an integer.');
        }

        return new self((int) $days, (int) config('consultations.join_opens_minutes_before'), (int) config('consultations.join_closes_minutes_after'));
    }

    /** D-46: joining an online visit opens before its start and closes after its planned end. */
    public function joinOpens(CarbonImmutable $startsAt): CarbonImmutable
    {
        return $startsAt->subMinutes($this->joinOpensMinutesBefore);
    }

    public function joinCloses(CarbonImmutable $endsAt): CarbonImmutable
    {
        return $endsAt->addMinutes($this->joinClosesMinutesAfter);
    }
}
