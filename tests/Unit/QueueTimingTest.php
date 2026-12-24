<?php

/*
 * TD-8: a queue gives a job back to another worker after retry_after. It must be longer than the longest a job may run, or a job still
 * running is started a second time.
 */

it('gives a job back only after the longest job has had to stop', function (string $connection) {
    preg_match("/'--timeout' => (\d+)/", (string) file_get_contents(app_path('Console/Commands/WorkQueues.php')), $worker);
    $timeouts = [(int) ($worker[1] ?? 0)];
    foreach (new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())), '/\.php$/') as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr((string) $file, strlen(app_path()) + 1, -4));
        if (class_exists($class) && ($timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null) !== null) {
            $timeouts[] = (int) $timeout;
        }
    }

    expect($worker)->not->toBeEmpty()->and(max($timeouts))->toBeGreaterThanOrEqual(120) // the file scans; guards the search above
        ->and((int) config("queue.connections.{$connection}.retry_after"))->toBeGreaterThan(max($timeouts));
})->with(['redis', 'database']);
