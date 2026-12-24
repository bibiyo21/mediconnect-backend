<?php

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Appointments\Jobs\ClearUndoneReschedulingFlags;
use App\Modules\Clinics\Events\ClinicDirectoryChanged;
use App\Modules\Discovery\Jobs\IndexClinicSearchDocument;
use App\Modules\Discovery\Jobs\IndexDoctorSearchDocument;
use App\Modules\Discovery\Jobs\IndexHmoSearchDocument;
use App\Modules\Discovery\Jobs\IndexSpecialtySearchDocument;
use App\Modules\Doctors\Events\DoctorDirectoryChanged;
use App\Modules\Doctors\Models\DoctorSpecialty;
use App\Modules\Hmo\Events\HmoDirectoryChanged;
use App\Modules\Scheduling\Events\AvailabilityUpdated;
use App\Modules\Scheduling\Events\SchedulingChanged;
use App\Modules\Scheduling\Jobs\RefreshDoctorAvailability;
use App\Modules\Specialties\Events\SpecialtyCatalogChanged;
use App\Shared\Jobs\DispatchOutbox;
use App\Shared\Services\Outbox;
use Database\Seeders\SpecialtySeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefusingQueue;

/*
 * TD-3: the relay hands an event's jobs to the queue before it marks the event as sent. A queue that refuses one leaves the event pending,
 * so it is relayed again; nothing is marked sent while its job is missing. Every dispatch of every listener of a registered event is listed.
 */

beforeEach(function () {
    seed_roles();
    $this->seed(SpecialtySeeder::class);
    $location = directory_clinic();
    $doctor = directory_doctor('ACTIVE', 'Dr. Ana Santos', $location);
    $this->ids = [
        'doctor' => $doctor->id, 'clinic' => $location->clinic_id,
        'specialty' => (string) DoctorSpecialty::where('doctor_profile_id', $doctor->id)->where('verification_status', 'CONFIRMED')->value('specialty_id'),
    ];
    $this->mock(HmoEligibility::class)->shouldReceive('doctorsWithAcceptance')->andReturn([$doctor->id]);
    DB::table('outbox_events')->update(['dispatched_at' => now()]); // the world's own events are not what is tested
    Bus::fake([DispatchOutbox::class]); // relay only when the test says so
    $this->queue = RefusingQueue::install();
});

dataset('hand-overs', [
    'doctor: search' => [DoctorDirectoryChanged::class, 'doctor', IndexDoctorSearchDocument::class],
    'doctor: clinic search' => [DoctorDirectoryChanged::class, 'doctor', IndexClinicSearchDocument::class],
    'doctor: specialty search' => [DoctorDirectoryChanged::class, 'doctor', IndexSpecialtySearchDocument::class],
    'doctor: availability' => [DoctorDirectoryChanged::class, 'doctor', RefreshDoctorAvailability::class],
    'clinic: search' => [ClinicDirectoryChanged::class, 'clinic', IndexClinicSearchDocument::class],
    'clinic: doctor search' => [ClinicDirectoryChanged::class, 'clinic', IndexDoctorSearchDocument::class],
    'clinic: availability' => [ClinicDirectoryChanged::class, 'clinic', RefreshDoctorAvailability::class],
    'specialty: search' => [SpecialtyCatalogChanged::class, 'specialty', IndexSpecialtySearchDocument::class],
    'specialty: doctor search' => [SpecialtyCatalogChanged::class, 'specialty', IndexDoctorSearchDocument::class],
    'hmo: search' => [HmoDirectoryChanged::class, 'doctor', IndexHmoSearchDocument::class],
    'hmo: doctor search' => [HmoDirectoryChanged::class, 'doctor', IndexDoctorSearchDocument::class],
    'scheduling: availability' => [SchedulingChanged::class, 'doctor', RefreshDoctorAvailability::class],
    'availability: search' => [AvailabilityUpdated::class, 'doctor', IndexDoctorSearchDocument::class],
    'availability: rescheduling flags' => [AvailabilityUpdated::class, 'doctor', ClearUndoneReschedulingFlags::class],
]);

it('leaves the event pending when the queue refuses a job, and hands it over on the retry', function (string $event, string $of, string $job) {
    app(Outbox::class)->record(new $event($this->ids[$of]));
    $row = fn () => DB::table('outbox_events')->whereNull('dispatched_at')->first();
    $this->queue->refuse = [$job];

    expect(app(Outbox::class)->relay())->toBe(0)->and($row()?->attempts)->toBe(1);

    $this->queue->refuse = [];
    $this->queue->pushed = [];
    $this->travel(3)->minutes();

    // A refused unique job must not stay locked: the retry has to push it.
    expect(app(Outbox::class)->relay())->toBe(1)->and($this->queue->jobs())->toContain($job)->and($row())->toBeNull();
})->with('hand-overs');

it('pushes every job while its event is still unmarked', function (string $event, string $of, string $job) {
    app(Outbox::class)->record(new $event($this->ids[$of]));
    $id = DB::table('outbox_events')->whereNull('dispatched_at')->value('id');
    $this->queue->context = fn () => DB::table('outbox_events')->where('id', $id)->value('dispatched_at');

    app(Outbox::class)->relay();

    expect($this->queue->jobs())->toContain($job)->and(array_filter(array_column($this->queue->pushed, 'context')))->toBe([]);
})->with('hand-overs');

it('covers every registered event', function () {
    $covered = [DoctorDirectoryChanged::class, ClinicDirectoryChanged::class, SpecialtyCatalogChanged::class, HmoDirectoryChanged::class, SchedulingChanged::class, AvailabilityUpdated::class];

    expect(array_values(config('outbox.events')))->toEqualCanonicalizing($covered);
});
