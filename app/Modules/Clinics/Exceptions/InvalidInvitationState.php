<?php

namespace App\Modules\Clinics\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** Accepted, declined, withdrawn, expired, or sent by someone who may no longer invite. */
final class InvalidInvitationState extends DomainException
{
    public static function closed(): self
    {
        return new self('This invitation is no longer open.');
    }

    public function errorCode(): ErrorCode
    {
        return ErrorCode::InvalidStateTransition;
    }
}
