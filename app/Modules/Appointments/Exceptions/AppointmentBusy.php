<?php

namespace App\Modules\Appointments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** A lock wait or deadlock: nothing changed, and the same Idempotency-Key may be retried. */
final class AppointmentBusy extends DomainException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::ConcurrentModification;
    }

    /** A routine refusal (a stale screen or a race): not worth a Sentry event (5.8-3). */
    public function report(): bool
    {
        return true;
    }
}
