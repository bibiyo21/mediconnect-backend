<?php

namespace App\Shared\OpenApi;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;

/**
 * Keys an answer carries only sometimes, where Scramble cannot see that and publishes them as required:
 * - a walk-in entry's `guest_phone` and `priority_note`: only in the detail of one entry, not on the board, the phone only for a guest
 *   (WalkInEntryResource);
 * - `realtime_sweep` of GET /ready: only where a WebSocket broadcaster is configured (HealthController).
 */
final class MarksOptionalKeys
{
    /** @var list<array{list<string>, list<string>}> the keys that identify the object, and those of them that are optional */
    private const array RULES = [
        [['guest_phone', 'priority_note'], ['guest_phone', 'priority_note']],
        [['database', 'realtime_sweep'], ['realtime_sweep']],
    ];

    public function __invoke(OpenApi $openApi): void
    {
        foreach ($openApi->components->schemas as $schema) {
            $this->walk($schema->type);
        }
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->responses ?? [] as $response) {
                    foreach ($response->content ?? [] as $schema) {
                        if ($schema instanceof Schema) {
                            $this->walk($schema->type);
                        }
                    }
                }
            }
        }
    }

    private function walk(mixed $type): void
    {
        if ($type instanceof AnyOf) {
            foreach ($type->items as $item) {
                $this->walk($item);
            }
        } elseif ($type instanceof ObjectType) {
            foreach (self::RULES as [$identifiedBy, $optional]) {
                if (array_diff($identifiedBy, array_keys($type->properties)) === []) {
                    $type->required = array_values(array_diff($type->required, $optional));
                }
            }
            foreach ($type->properties as $property) {
                $this->walk($property);
            }
        }
    }
}
