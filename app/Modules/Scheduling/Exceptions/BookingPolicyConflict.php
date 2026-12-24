<?php

namespace App\Modules\Scheduling\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** The booking settings changed since the client read them (409 CONCURRENT_MODIFICATION). */
final class BookingPolicyConflict extends DomainException
{
    public static function staleVersion(int $current): self
    {
        return new self("These settings were changed by someone else (now version {$current}). Reload them and try again.");
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::ConcurrentModification;
    }
}
