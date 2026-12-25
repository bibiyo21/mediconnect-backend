<?php

namespace App\Shared\OpenApi;

use Dedoc\Scramble\Support\Generator\Combined\AllOf;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * A sign-in answer carries `tokens` only for a client without a session cookie (IssuedSession::toArray). Scramble cannot see that the key
 * is conditional and publishes it as required; this removes it from `required` wherever it stands beside `mfa` and `device_id`.
 */
final class MarksOptionalTokens
{
    public function __invoke(OpenApi $openApi): void
    {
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

    private function walk(?Type $type): void
    {
        if ($type instanceof ObjectType) {
            if (isset($type->properties['tokens'], $type->properties['mfa'], $type->properties['device_id'])) {
                $type->required = array_values(array_diff($type->required, ['tokens']));
            }
            foreach ($type->properties as $property) {
                $this->walk($property);
            }
        } elseif ($type instanceof ArrayType) {
            $this->walk($type->items);
        } elseif ($type instanceof AnyOf || $type instanceof AllOf) {
            foreach ($type->items as $item) {
                $this->walk($item);
            }
        }
    }
}
