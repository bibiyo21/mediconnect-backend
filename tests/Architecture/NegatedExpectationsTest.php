<?php

/*
 * `->not->toContain('a', 'b')` and `->not->toHaveKeys([...])` fail only when EVERY value is present, so as privacy checks they cannot
 * fail. One negated expectation per value.
 */
it('never negates an expectation over several values', function () {
    $found = [];
    $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__))), '/Test\.php$/');
    foreach ($files as $file) {
        $code = (string) file_get_contents((string) $file);
        if ((string) $file !== __FILE__ && preg_match('/not->toHaveKeys\(|not->toContain\(\s*(?:\'[^\']*\'|"[^"]*"|[\w$>\[\]:.-]+)\s*,/', $code) === 1) {
            $found[] = (string) $file;
        }
    }

    expect($found)->toBe([]);
});
