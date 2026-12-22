<?php

namespace App\Modules\WalkIns\Realtime;

use App\Modules\Hmo\Contracts\WalkInCoverageHints;
use App\Modules\WalkIns\Models\WalkInQueue;
use App\Modules\WalkIns\Models\WalkInQueueEntry;
use Illuminate\Support\Facades\DB;

final class CoverageHints implements WalkInCoverageHints
{
    public function __construct(private readonly QueueRealtime $realtime) {}

    public function answered(string $entryId): void
    {
        DB::afterCommit(function () use ($entryId) {
            $entry = WalkInQueueEntry::query()->find($entryId);
            $queue = $entry === null ? null : WalkInQueue::query()->find($entry->walkin_queue_id);
            if ($entry !== null && $queue !== null) {
                $this->realtime->entryChanged($queue, $entry);
            }
        });
    }
}
