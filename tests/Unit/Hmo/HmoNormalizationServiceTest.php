<?php

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\Services\HmoNormalizationService;
use App\Shared\Exceptions\InvalidValue;

/*
 * §13.1 normalization against the labelled set (tests/Fixtures/Hmo/labelled-names.json, synthetic names only). The same set later tunes
 * the matching thresholds (§13.4); key_equal=false pairs that are the same organization are deliberately left to fuzzy matching.
 */

/** @return array<string, mixed> */
function hmo_labelled_set(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Hmo/labelled-names.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('produces the labelled normalized name and match key, keeping the original untouched', function (string $input, string $normalized, string $key) {
    $result = (new HmoNormalizationService)->normalize($input);

    expect($result->original)->toBe($input)
        ->and($result->normalizedName)->toBe($normalized)
        ->and($result->matchKey)->toBe($key);
})->with(fn () => array_map(fn (array $c) => [$c['input'], $c['normalized_name'], $c['match_key']], hmo_labelled_set()['normalization']));

it('rejects input with no letters or digits', function (string $input) {
    (new HmoNormalizationService)->normalize($input);
})->with(fn () => array_map(fn (string $s) => [$s], hmo_labelled_set()['invalid']))->throws(InvalidValue::class);

it('gives equal match keys exactly for the pairs labelled key_equal', function (string $a, string $b, bool $keyEqual) {
    $service = new HmoNormalizationService;

    expect($service->normalize($a)->matchKey === $service->normalize($b)->matchKey)->toBe($keyEqual);
})->with(fn () => array_map(fn (array $p) => [$p['a'], $p['b'], $p['key_equal']], hmo_labelled_set()['pairs']));

it('never merges different organizations into one key', function () {
    $service = new HmoNormalizationService;
    foreach (hmo_labelled_set()['pairs'] as $pair) {
        if (! $pair['same_organization']) {
            expect($service->normalize($pair['a'])->matchKey)->not->toBe($service->normalize($pair['b'])->matchKey);
        }
    }
});

it('is idempotent: normalizing a normalized name changes nothing', function () {
    $service = new HmoNormalizationService;
    foreach (hmo_labelled_set()['normalization'] as $case) {
        $again = $service->normalize($case['normalized_name']);
        expect($again->normalizedName)->toBe($case['normalized_name'])->and($again->matchKey)->toBe($case['match_key']);
    }
});

it('is bound as the module contract', function () {
    expect(app(HmoNameNormalizer::class))->toBeInstanceOf(HmoNormalizationService::class);
});
