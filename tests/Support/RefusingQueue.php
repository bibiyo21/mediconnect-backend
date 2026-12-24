<?php

namespace Tests\Support;

use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * A queue that behaves like the Redis one towards transactions (after_commit on), records what is pushed and never runs it. It can refuse a
 * job class, as an unreachable Redis would.
 */
final class RefusingQueue extends SyncQueue
{
    /** @var list<class-string> */
    public array $refuse = [];

    /** @var list<array{job: class-string, context: mixed}> */
    public array $pushed = [];

    /** @var (\Closure(): mixed)|null read at the moment of each push */
    public ?\Closure $context = null;

    public function __construct()
    {
        parent::__construct(dispatchAfterCommit: true);
    }

    /** Makes it the default connection for the rest of the test. */
    public static function install(): self
    {
        $queue = new self;
        Queue::extend('refusing', fn () => new class($queue)
        {
            public function __construct(private readonly RefusingQueue $queue) {}

            /** @param array<string, mixed> $config */
            public function connect(array $config): RefusingQueue
            {
                return $this->queue;
            }
        });
        config(['queue.connections.refusing' => ['driver' => 'refusing'], 'queue.default' => 'refusing']);

        return $queue;
    }

    /** @return list<class-string> */
    public function jobs(): array
    {
        return array_column($this->pushed, 'job');
    }

    protected function executeJob($job, $data = '', $queue = null)
    {
        if (in_array($job::class, $this->refuse, true)) {
            throw new RuntimeException('The queue refused the job.');
        }
        $this->pushed[] = ['job' => $job::class, 'context' => $this->context === null ? null : ($this->context)()];

        return 0;
    }
}
