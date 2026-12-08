<?php

namespace App\Modules\Scheduling\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** Someone else is working on this time right now. Nothing changed, and the same Idempotency-Key may be retried. */
final class SlotBusy extends DomainException
{
    public function __construct(string $message = 'Someone is reserving this time right now. Please try again.')
    {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::ConcurrentModification;
    }

    public function report(): bool
    {
        return true;
    }
}
