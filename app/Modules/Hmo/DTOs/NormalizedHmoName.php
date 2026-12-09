<?php

namespace App\Modules\Hmo\DTOs;

/**
 * An HMO name in its three forms: the input exactly as given (always stored untouched), `normalizedName` (lowercase, accents and
 * punctuation unified, legal suffixes kept) and `matchKey` (trailing corporate suffixes removed, no spaces) for comparison only.
 */
final readonly class NormalizedHmoName
{
    public function __construct(
        public string $original,
        public string $normalizedName,
        public string $matchKey,
    ) {}
}
