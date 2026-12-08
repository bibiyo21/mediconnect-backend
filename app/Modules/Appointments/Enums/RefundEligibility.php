<?php

namespace App\Modules\Appointments\Enums;

/** What the booking policy allows to be refunded of money paid (D-22). It is a record, not a refund: no money moves in 6.1. */
enum RefundEligibility: string
{
    case Full = 'FULL';
    case Partial = 'PARTIAL';
    case None = 'NONE';

    public static function fromPercent(int $percent): self
    {
        return match (true) {
            $percent >= 100 => self::Full,
            $percent <= 0 => self::None,
            default => self::Partial,
        };
    }
}
