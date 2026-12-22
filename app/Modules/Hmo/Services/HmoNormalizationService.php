<?php

namespace App\Modules\Hmo\Services;

use App\Modules\Hmo\Contracts\HmoNameNormalizer;
use App\Modules\Hmo\DTOs\NormalizedHmoName;
use App\Shared\Exceptions\InvalidValue;
use Normalizer;

/**
 * HMO name normalization (§13.1, architecture.md §11.2). Deterministic and free of I/O: Unicode NFKC, lowercase, accents stripped,
 * hyphens and dashes to spaces, "&" to "and", apostrophes and periods dropped, any other punctuation to a space, whitespace collapsed.
 * The match key then drops trailing corporate suffixes ("inc", "corp", "philippines", ...) and every space. The legal name itself is
 * never rewritten: callers store the original next to both keys.
 */
final class HmoNormalizationService implements HmoNameNormalizer
{
    /** Trailing tokens dropped from the match key only. */
    private const SUFFIXES = [
        'inc', 'incorporated', 'corp', 'corporation', 'co', 'company', 'ltd', 'limited', 'llc', 'plc',
        'philippines', 'phils', 'phil', 'ph', 'pilipinas',
    ];

    /** Dropped only when they precede a suffix already dropped ("... of the philippines, inc."). */
    private const CONNECTORS = ['of', 'the'];

    public function normalize(string $input): NormalizedHmoName
    {
        $text = Normalizer::normalize($input, Normalizer::FORM_KC);
        if ($text === false) {
            throw new InvalidValue('The HMO name is not valid text.');
        }

        $text = mb_strtolower($text, 'UTF-8');
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $text : $decomposed);
        $text = (string) preg_replace('/[\p{Pd}\x{2212}]+/u', ' ', $text);
        $text = str_replace('&', ' and ', $text);
        $text = (string) preg_replace("/['`.\x{2018}\x{2019}\x{02BC}]+/u", '', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($normalized === '') {
            throw new InvalidValue('The HMO name must contain letters or digits.');
        }

        // NFKC and "&" lengthen text; the name and key columns are VARCHAR(255) (the key is never longer than the name).
        if (mb_strlen($normalized) > 255) {
            throw new InvalidValue('The HMO name is too long.');
        }

        return new NormalizedHmoName($input, $normalized, $this->matchKey(explode(' ', $normalized)));
    }

    /** @param  list<string>  $tokens */
    private function matchKey(array $tokens): string
    {
        $kept = $tokens;
        $stripped = false;
        while ($kept !== []) {
            $last = $kept[array_key_last($kept)];
            if (in_array($last, self::SUFFIXES, true) || ($stripped && in_array($last, self::CONNECTORS, true))) {
                array_pop($kept);
                $stripped = true;

                continue;
            }
            break;
        }

        // A name made only of suffixes keeps them all rather than collapsing to an empty key.
        return implode('', $kept === [] ? $tokens : $kept);
    }
}
