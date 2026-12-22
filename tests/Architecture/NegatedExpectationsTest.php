<?php

/*
 * `->not->toContain('a', 'b')` and `->not->toHaveKeys([...])` fail only when EVERY value is present, so as privacy checks they cannot
 * fail. One negated expectation per value.
 */

/**
 * Lines of `->not->toContain(...)` with more than one value (a top-level comma or a spread), and of any `->not->toHaveKeys(...)`.
 * Read with PHP's tokenizer, so variables, calls, concatenations and array items are all seen.
 *
 * @return list<int>
 */
function negated_over_several(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $t) => ! $t->isIgnorable()));
    $lines = [];
    foreach ($tokens as $i => $token) {
        if ($token->text !== 'not' || ($tokens[$i + 1]->text ?? '') !== '->') {
            continue;
        }
        $method = $tokens[$i + 2]->text ?? '';
        if ($method === 'toHaveKeys') {
            $lines[] = $token->line;
        }
        if ($method !== 'toContain') {
            continue;
        }
        $depth = 0;
        for ($j = $i + 3; $j < count($tokens); $j++) {
            $text = $tokens[$j]->text;
            if (in_array($text, ['(', '[', '{', '${', '{$'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && ($text === '...' || ($text === ',' && ($tokens[$j + 1]->text ?? '') !== ')'))) {
                $lines[] = $token->line;
                break;
            }
        }
    }

    return $lines;
}

it('sees the forms a negated check over several values can take', function (string $arguments, bool $flagged) {
    expect(negated_over_several("<?php expect(\$x)->not->toContain({$arguments});") !== [])->toBe($flagged);
})->with([
    ["'a', 'b'", true],
    ["\$user->email(), 'b'", true],
    ["'a'.\$x, 'b'", true],
    ["\$row['id'], 'b'", true],
    ['...$names', true],
    ["'a'", false],
    ["implode(',', \$x)", false],
    ['"{$a}, {$b}"', false],
    ["'a',", false],
]);

it('never negates an expectation over several values', function () {
    $found = [];
    $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__))), '/\.php$/');
    foreach ($files as $file) {
        foreach (negated_over_several((string) file_get_contents((string) $file)) as $line) {
            $found[] = "{$file}:{$line}";
        }
    }

    expect($found)->toBe([]);
});
