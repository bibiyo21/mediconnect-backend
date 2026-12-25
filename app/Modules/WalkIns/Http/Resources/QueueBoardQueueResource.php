<?php

namespace App\Modules\WalkIns\Http\Resources;

use App\Modules\WalkIns\DTOs\EntryView;
use App\Modules\WalkIns\Models\WalkInQueue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One queue on the staff board: the queue's own record, its doctor and its live entries.
 *
 * @property array{queue: WalkInQueue, doctor_name: string|null, live_count: int, entries: list<EntryView>} $resource
 */
final class QueueBoardQueueResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            ...(new QueueResource($row['queue']))->toArray($request),
            /** @var string|null */
            'doctor_name' => $row['doctor_name'],
            /**
             * Entries still in the queue (REGISTERED, WAITING, CALLED, IN_CONSULTATION, SKIPPED).
             *
             * @var int
             */
            'live_count' => $row['live_count'],
            /** In call order: in consultation and called, then waiting by the queue rule, then skipped. */
            'entries' => WalkInEntryResource::collection($row['entries']),
        ];
    }
}
