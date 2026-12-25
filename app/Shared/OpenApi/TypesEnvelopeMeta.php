<?php

namespace App\Shared\OpenApi;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * `meta` of a success envelope is always an object (ApiResponse::success sends `{}` when there is nothing). Scramble reads the empty case
 * as a string; this publishes it as the object it is.
 */
final class TypesEnvelopeMeta
{
    public function __invoke(OpenApi $openApi): void
    {
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->responses ?? [] as $response) {
                    foreach ($response->content ?? [] as $schema) {
                        if ($schema instanceof Schema) {
                            $this->fix($schema->type);
                        }
                    }
                }
            }
        }
    }

    private function fix(Type $type): void
    {
        if ($type instanceof AnyOf) {
            foreach ($type->items as $item) {
                $this->fix($item);
            }
        } elseif ($type instanceof ObjectType && isset($type->properties['success'], $type->properties['meta']) && $this->readAsString($type->properties['meta'])) {
            $type->properties['meta'] = $this->objectOf($type->properties['meta']);
        }
    }

    /** The alternative that names its fields, where there is one (review book12 B-1); else an object with none. */
    private function objectOf(Type $meta): Type
    {
        $filled = array_values(array_filter($meta instanceof AnyOf ? $meta->items : [], fn (Type $item) => $item instanceof ObjectType && $item->properties !== []));

        return match (count($filled)) {
            0 => new ObjectType,
            1 => $filled[0],
            default => (new AnyOf)->setItems($filled),
        };
    }

    /** A string, or (where `[]` was passed) a string or an empty array. */
    private function readAsString(Type $meta): bool
    {
        return $meta instanceof StringType || ($meta instanceof AnyOf && array_any($meta->items, fn (Type $item) => $item instanceof StringType));
    }
}
