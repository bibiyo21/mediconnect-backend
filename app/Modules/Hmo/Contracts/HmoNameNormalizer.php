<?php

namespace App\Modules\Hmo\Contracts;

use App\Modules\Hmo\DTOs\NormalizedHmoName;
use App\Shared\Exceptions\InvalidValue;

/**
 * The one normalization of an HMO name (§13.1, architecture.md §11.2). Used on import, admin edit, alias creation and user input, so the
 * keys it produces are comparable everywhere.
 */
interface HmoNameNormalizer
{
    /** @throws InvalidValue when nothing comparable is left (empty or punctuation only) */
    public function normalize(string $input): NormalizedHmoName;
}
