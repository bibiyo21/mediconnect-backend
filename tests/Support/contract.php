<?php

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/*
 * Every successful JSON answer a test receives is compared with what openapi/openapi.json publishes for that route (review book8 A-2): the
 * types, the required keys, keys the document does not name, and values outside a published enum. A finding says where and which types,
 * never a value. No schema package: the document uses only $ref, anyOf, oneOf, allOf, type, properties, required, items and additionalProperties.
 */

/** @return array<string, mixed> */
function contract_document(): array
{
    static $document = null;

    return $document ??= json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function contract_mismatches(Request $request, Response $response): array
{
    $route = $request->route();
    $status = $response->getStatusCode();
    if ($route === null || $status < 200 || $status > 299 || ! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
        return [];
    }
    $path = '/'.ltrim((string) preg_replace('#^api/v1#', '', $route->uri()), '/');
    $operation = contract_document()['paths'][$path][strtolower($request->getMethod())] ?? null;
    if ($operation === null) {
        return [];
    }
    $name = $request->getMethod().' '.$path.' '.$status;
    $published = $operation['responses'][$status] ?? null;
    // A replayed or repeated write may answer 200 where the first answered 201: the same body.
    $published ??= $status === 200 ? ($operation['responses'][201] ?? null) : null;
    $schema = $published['content']['application/json']['schema'] ?? null;
    if ($schema === null) {
        return $published === null ? ["{$name}: this status is not published"] : [];
    }
    $body = json_decode((string) $response->getContent());

    return array_values(array_unique(array_map(fn (string $finding) => "{$name}: {$finding}", contract_check($schema, $body, '$'))));
}

/**
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function contract_check(array $schema, mixed $value, string $at): array
{
    $schema = contract_resolve($schema);
    foreach (['anyOf', 'oneOf'] as $any) {
        if (isset($schema[$any])) {
            $best = null;
            foreach ($schema[$any] as $branch) {
                $found = contract_check($branch, $value, $at);
                if ($found === []) {
                    return [];
                }
                // Report the closest branch, not the `null` or the bare object (the empty case) beside it.
                $said = contract_resolve($branch);
                if (($said['type'] ?? null) !== 'null' && $said !== ['type' => 'object'] && ($best === null || count($found) < count($best))) {
                    $best = $found;
                }
            }

            return $best ?? $found;
        }
    }
    $types = (array) ($schema['type'] ?? []);
    $actual = match (true) {
        $value === null => 'null',
        is_bool($value) => 'boolean',
        is_int($value) => 'integer',
        is_float($value) => 'number',
        is_string($value) => 'string',
        is_array($value) => 'array',
        default => 'object',
    };
    if ($types !== [] && ! in_array($actual, $types, true) && ! ($actual === 'integer' && in_array('number', $types, true))) {
        return ["{$at} is ".$actual.', published as '.implode('|', $types)];
    }
    // Scalars only; null is the type's matter (the document leaves it out of some nullable enums).
    if ($value !== null && is_scalar($value) && isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
        return ["{$at} is not one of the published values"];
    }
    $found = [];
    if ($actual === 'array' && isset($schema['items'])) {
        foreach ($value as $item) {
            array_push($found, ...contract_check($schema['items'], $item, "{$at}[]"));
        }
    }
    if ($actual === 'object') {
        $value = get_object_vars($value);
        $properties = $schema['properties'] ?? null;
        foreach ($schema['required'] ?? [] as $key) {
            if (! array_key_exists($key, $value)) {
                $found[] = "{$at}.{$key} is missing, published as always present";
            }
        }
        foreach ($value as $key => $item) {
            if (isset($properties[$key])) {
                array_push($found, ...contract_check($properties[$key], $item, "{$at}.{$key}"));
            } elseif (is_array($schema['additionalProperties'] ?? null)) {
                array_push($found, ...contract_check($schema['additionalProperties'], $item, "{$at}.*"));
            } elseif (($properties !== null || in_array('object', $types, true)) && ($schema['additionalProperties'] ?? null) !== true) {
                // A filled object published without any fields is reported too (review book12 B-1).
                $found[] = "{$at}.{$key} is not published";
            }
        }
    }

    return $found;
}

/**
 * Follows `$ref` and merges `allOf` into one schema.
 *
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function contract_resolve(array $schema): array
{
    if (isset($schema['$ref'])) {
        return contract_resolve(contract_document()['components']['schemas'][basename($schema['$ref'])] ?? []);
    }
    if (isset($schema['allOf'])) {
        $merged = ['properties' => [], 'required' => []];
        foreach ($schema['allOf'] as $part) {
            $part = contract_resolve($part);
            $merged['type'] = $part['type'] ?? $merged['type'] ?? [];
            $merged['properties'] += $part['properties'] ?? [];
            array_push($merged['required'], ...($part['required'] ?? []));
        }

        return $merged;
    }

    return $schema;
}
