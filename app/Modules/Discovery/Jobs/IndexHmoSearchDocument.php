<?php

namespace App\Modules\Discovery\Jobs;

use App\Modules\Discovery\Services\HmoDocuments;
use App\Modules\Discovery\Services\SearchIndexer;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Rebuilds one organization's document from PostgreSQL, or removes it when it is no longer public. Idempotent and order-independent. */
final class IndexHmoSearchDocument implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $hmoId)
    {
        $this->onQueue('search');
    }

    public function uniqueId(): string
    {
        return $this->hmoId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }

    public function handle(HmoDocuments $builder, SearchIndexer $indexer): void
    {
        $indexer->replace('hmos', 'hmo_id', $this->hmoId, $builder->forHmo($this->hmoId));
    }
}
