<?php

namespace App\Modules\Payments\Exceptions;

use App\Shared\Enums\ErrorCode;
use App\Shared\Exceptions\DomainException;

/** A commission rule change that cannot be made: 422 with the field named, 409 when it clashes with the rules already set, or 409 when a lock wait ended. */
final class CommissionRuleRefused extends DomainException
{
    /** @param array<string, list<string>> $fieldErrors */
    public function __construct(private readonly string $reason, string $message, private readonly ErrorCode $error = ErrorCode::InvalidStateTransition, private readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }

    public static function field(string $field, string $reason, string $message): self
    {
        return new self($reason, $message, ErrorCode::ValidationFailed, [$field => [$message]]);
    }

    /** A lock wait or deadlock: nothing changed, and the same Idempotency-Key may be retried. */
    public static function busy(): self
    {
        return new self('busy', 'Another change to the commission rules is in progress. Try again.', ErrorCode::ConcurrentModification);
    }

    public function errorCode(): ErrorCode
    {
        return $this->error;
    }

    public function errors(): array
    {
        return $this->fieldErrors;
    }

    public function report(): bool
    {
        return true;
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }
}
