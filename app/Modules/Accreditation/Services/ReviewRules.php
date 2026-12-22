<?php

namespace App\Modules\Accreditation\Services;

use App\Modules\Hmo\Exceptions\HmoRefused;
use App\Shared\Enums\ErrorCode;

/** Shared by the acceptance and accreditation workflows. */
final class ReviewRules
{
    public static function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    /** The end date of a row being ended today: never before its own start (database check). */
    public static function endedOn(string $from, ?string $until): string
    {
        $today = self::today();

        return max($from, $until === null || $until > $today ? $today : $until);
    }

    public static function conflictOfInterest(): HmoRefused
    {
        return new HmoRefused('conflict_of_interest', 'Somebody else must review this: you submitted it or it concerns you or your clinic.', ErrorCode::Forbidden);
    }
}
