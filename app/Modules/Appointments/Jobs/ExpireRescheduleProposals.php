<?php

namespace App\Modules\Appointments\Jobs;

use App\Modules\Appointments\Services\RescheduleProposals;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: unanswered reschedule proposals past their expiry become EXPIRED and their time reopens (D-22b). */
final class ExpireRescheduleProposals implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->onQueue('scheduling');
    }

    public function handle(RescheduleProposals $proposals): void
    {
        $proposals->expireDue();
    }
}
