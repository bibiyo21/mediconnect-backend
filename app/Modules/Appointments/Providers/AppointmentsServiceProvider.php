<?php

namespace App\Modules\Appointments\Providers;

use App\Modules\Appointments\Contracts\BookingTermsQuote;
use App\Modules\Appointments\Contracts\CheckOutAppointments;
use App\Modules\Appointments\Contracts\ConsultationVisits;
use App\Modules\Appointments\Contracts\CoverageAppointments;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\Contracts\UnpaidAppointments;
use App\Modules\Appointments\Jobs\ClearUndoneReschedulingFlags;
use App\Modules\Appointments\Services\BookingTermsCalculator;
use App\Modules\Appointments\Services\CheckOutAppointmentsService;
use App\Modules\Appointments\Services\ConsultationVisitsService;
use App\Modules\Appointments\Services\CoverageAppointmentsService;
use App\Modules\Appointments\Services\PayableAppointmentsService;
use App\Modules\Appointments\Services\UnpaidAppointmentsService;
use App\Modules\Presence\Events\PresenceChanged;
use App\Modules\Scheduling\Events\AvailabilityUpdated;
use App\Shared\Services\Fingerprint;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Appointments: check-out flagging (Phase 5) and booking (increment 6.1). */
final class AppointmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(BookingTermsQuote::class, BookingTermsCalculator::class);
        $this->app->bind(ConsultationVisits::class, ConsultationVisitsService::class);
        $this->app->bind(CoverageAppointments::class, CoverageAppointmentsService::class);
        $this->app->bind(CheckOutAppointments::class, CheckOutAppointmentsService::class);
        $this->app->bind(UnpaidAppointments::class, UnpaidAppointmentsService::class);
        $this->app->bind(PayableAppointments::class, PayableAppointmentsService::class);
    }

    public function boot(): void
    {
        $who = fn (Request $request): string => (string) ($request->user()?->getAuthIdentifier() ?? Fingerprint::ip($request->ip()));
        RateLimiter::for('appointment-write', fn (Request $request) => Limit::perMinute((int) config('appointments.limits.write_per_minute'))->by('appointment-write:'.$who($request)));
        RateLimiter::for('appointment-read', fn (Request $request) => Limit::perMinute((int) config('appointments.limits.read_per_minute'))->by('appointment-read:'.$who($request)));

        RateLimiter::for('appointment-awaiting', fn (Request $request) => Limit::perMinute((int) config('appointments.limits.awaiting_per_minute'))->by('appointment-awaiting:'.$who($request)));

        // D-22a: an undone schedule change shows as a rebuilt availability, an undone check-out as a presence change.
        // From the outbox relay: pushed before the event is marked, so a refused push leaves it pending (architecture.md §15.3).
        Event::listen(AvailabilityUpdated::class, fn (AvailabilityUpdated $e) => ClearUndoneReschedulingFlags::dispatch($e->id)->beforeCommit());
        Event::listen(PresenceChanged::class, fn (PresenceChanged $e) => ClearUndoneReschedulingFlags::dispatch($e->doctorProfileId)->afterCommit());

        Route::middleware('api')->prefix('api/v1')->group(__DIR__.'/../Routes/api.php');
    }
}
