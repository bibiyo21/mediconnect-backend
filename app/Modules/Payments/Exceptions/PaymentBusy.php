<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** A lock wait or deadlock: nothing changed, and the same Idempotency-Key may be retried. */
final class PaymentBusy extends DomainException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::ConcurrentModification;
    }

    public function report(): bool
    {
        return true;
    }
}
