<?php

namespace App\Modules\Discovery\Listeners;

use App\Modules\Accreditation\Contracts\HmoEligibility;
use App\Modules\Clinics\Events\ClinicDirectoryChanged;
use App\Modules\Clinics\Models\ClinicLocation;
use App\Modules\Clinics\Models\DoctorClinicAssignment;
use App\Modules\Discovery\Jobs\IndexClinicSearchDocument;
use App\Modules\Discovery\Jobs\IndexDoctorSearchDocument;
use App\Modules\Discovery\Jobs\IndexHmoSearchDocument;
use App\Modules\Discovery\Jobs\IndexSpecialtySearchDocument;
use App\Modules\Doctors\Events\DoctorDirectoryChanged;
use App\Modules\Doctors\Models\DoctorSpecialty;
use App\Modules\Hmo\Events\HmoDirectoryChanged;
use App\Modules\Scheduling\Events\AvailabilityUpdated;
use App\Modules\Specialties\Events\SpecialtyCatalogChanged;

/**
 * Turns directory events (from the outbox relay) into index jobs on the
 * `search` queue. A change can affect other documents: a clinic rename shows
 * on its doctors' documents, a doctor change moves clinic and specialty counts.
 *
 * Jobs are pushed before the relay marks the event (beforeCommit), so a refused push leaves it pending (architecture.md §15.3).
 */
final class QueueSearchIndexing
{
    public function handleDoctor(DoctorDirectoryChanged $event): void
    {
        IndexDoctorSearchDocument::dispatch($event->id)->beforeCommit();
        $clinicIds = ClinicLocation::whereIn('id', DoctorClinicAssignment::where('doctor_profile_id', $event->id)->where('status', 'ACTIVE')->select('clinic_location_id'))->pluck('clinic_id')->unique();
        foreach ($clinicIds as $clinicId) {
            IndexClinicSearchDocument::dispatch((string) $clinicId)->beforeCommit();
        }
        foreach (DoctorSpecialty::where('doctor_profile_id', $event->id)->pluck('specialty_id')->unique() as $specialtyId) {
            IndexSpecialtySearchDocument::dispatch((string) $specialtyId)->beforeCommit();
        }
    }

    /** The projection was rebuilt (4.8): the doctor's availability fields and rank score change. */
    public function handleAvailability(AvailabilityUpdated $event): void
    {
        IndexDoctorSearchDocument::dispatch($event->id)->beforeCommit();
    }

    public function handleClinic(ClinicDirectoryChanged $event): void
    {
        IndexClinicSearchDocument::dispatch($event->id)->beforeCommit();
        $locations = ClinicLocation::where('clinic_id', $event->id)->select('id');
        foreach (DoctorClinicAssignment::whereIn('clinic_location_id', $locations)->where('status', 'ACTIVE')->pluck('doctor_profile_id')->unique() as $doctorId) {
            IndexDoctorSearchDocument::dispatch((string) $doctorId)->beforeCommit();
        }
    }

    public function handleHmo(HmoDirectoryChanged $event): void
    {
        IndexHmoSearchDocument::dispatch($event->id)->beforeCommit();
        // The doctor filter follows the organization's listing and plans (D-29).
        foreach (app(HmoEligibility::class)->doctorsWithAcceptance($event->id) as $doctorId) {
            IndexDoctorSearchDocument::dispatch($doctorId)->beforeCommit();
        }
    }

    public function handleSpecialty(SpecialtyCatalogChanged $event): void
    {
        IndexSpecialtySearchDocument::dispatch($event->id)->beforeCommit();
        foreach (DoctorSpecialty::where('specialty_id', $event->id)->where('verification_status', 'CONFIRMED')->pluck('doctor_profile_id')->unique() as $doctorId) {
            IndexDoctorSearchDocument::dispatch((string) $doctorId)->beforeCommit();
        }
    }
}
