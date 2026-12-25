<?php

/*
 * The check TestCase runs on every successful answer (review book8 A-2, tests/Support/contract.php): it must see a wrong type, a missing
 * key and a key the document does not name, and report places and types only.
 */

it('sees a wrong type, a missing key and an unpublished key, without repeating a value', function () {
    $schema = ['type' => 'object', 'required' => ['id', 'count'], 'properties' => [
        'id' => ['type' => 'string'], 'count' => ['type' => 'integer'], 'note' => ['type' => ['string', 'null']],
        'items' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'null'], ['type' => 'object', 'required' => ['n'], 'properties' => ['n' => ['type' => 'number']]]]]],
    ]];
    $body = json_decode('{"id": 7, "note": null, "secret": "s3cret", "items": [null, {"n": 1}, {"n": "one"}]}');

    $found = contract_check($schema, $body, '$');

    expect($found)->toBe([
        '$.count is missing, published as always present',
        '$.id is integer, published as string',
        '$.secret is not published',
        '$.items[].n is string, published as number',
    ])->and(implode(' ', $found))->not->toContain('s3cret')
        ->and(contract_check($schema, json_decode('{"id": "a", "count": 1, "items": []}'), '$'))->toBe([]);
});
