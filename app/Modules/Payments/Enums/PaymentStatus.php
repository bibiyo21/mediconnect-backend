<?php

namespace App\Modules\Payments\Enums;

/** CLAUDE.md §14.3. */
enum PaymentStatus: string
{
    case Initiated = 'INITIATED';
    case Pending = 'PENDING';
    case Authorized = 'AUTHORIZED';
    case Paid = 'PAID';
    case Failed = 'FAILED';
    case Expired = 'EXPIRED';
    case Cancelled = 'CANCELLED';
    case PartiallyRefunded = 'PARTIALLY_REFUNDED';
    case Refunded = 'REFUNDED';

    /** @return list<string> still waiting for the gateway's answer (the predicate of uq_payments_one_open) */
    public static function open(): array
    {
        return [self::Initiated->value, self::Pending->value, self::Authorized->value];
    }

    /** Money was taken. */
    public function isCaptured(): bool
    {
        return in_array($this, [self::Paid, self::PartiallyRefunded, self::Refunded], true);
    }
}
