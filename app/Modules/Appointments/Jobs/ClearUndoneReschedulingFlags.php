<?php

namespace App\Modules\Appointments\Jobs;

use App\Modules\Appointments\Services\UndoneChanges;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Re-checks one doctor's flagged appointments after their schedule or presence changed (D-22a). Safe to repeat. */
final class ClearUndoneReschedulingFlags implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $doctorId)
    {
        $this->onQueue('scheduling');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(UndoneChanges $changes): void
    {
        $changes->clearFor($this->doctorId);
    }
}
