<?php

namespace App\Modules\Appointments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

final class InvalidAppointmentTransition extends DomainException
{
    /** @param array<string, list<string>> $fieldErrors */
    public function __construct(string $message = '', private readonly ?string $reason = null, private readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::InvalidStateTransition;
    }

    public function errors(): array
    {
        return $this->fieldErrors;
    }

    public function reasonCode(): ?string
    {
        return $this->reason;
    }

    /** A routine refusal (a stale screen or a race): not worth a Sentry event (5.8-3). */
    public function report(): bool
    {
        return true;
    }
}
