<?php

namespace App\Modules\Hmo\Events;

use App\Shared\Events\DomainEvent;

/**
 * An organization or its verified aliases changed (created, edited, verified, retired or merged): its search document must be rebuilt
 * (architecture.md §12.3). Carries only the id; the indexer reloads current state from PostgreSQL.
 */
final class HmoDirectoryChanged implements DomainEvent
{
    public function __construct(public readonly string $id) {}

    public static function eventType(): string
    {
        return 'hmos.directory_changed';
    }

    public function aggregateType(): string
    {
        return 'hmo';
    }

    public function aggregateId(): string
    {
        return $this->id;
    }

    public function payload(): array
    {
        return [];
    }

    public static function fromOutbox(string $aggregateId, array $payload): static
    {
        return new self($aggregateId);
    }
}
