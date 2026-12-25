<?php

namespace App\Modules\Appointments\Jobs;

use App\Modules\Appointments\Services\AppointmentActions;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: bookings the clinic did not answer by their deadline become EXPIRED and their time reopens (booking fees increment 6). */
final class ExpireUnansweredBookings implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->onQueue('scheduling');
    }

    public function handle(AppointmentActions $appointments): void
    {
        $appointments->expireUnanswered();
    }
}
