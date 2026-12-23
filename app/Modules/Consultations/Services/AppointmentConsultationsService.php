<?php

namespace App\Modules\Consultations\Services;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Consultations\Contracts\AppointmentConsultations;
use App\Modules\Consultations\DTOs\AppointmentVisit;
use App\Modules\Consultations\Enums\ConsultationStatus;
use App\Modules\Consultations\Models\Consultation;
use App\Modules\Video\Contracts\VideoRooms;

final class AppointmentConsultationsService implements AppointmentConsultations
{
    public function __construct(private readonly VideoRooms $rooms, private readonly ConsultationsConfig $config, private readonly RecordsAudit $audit) {}

    public function confirmed(AppointmentVisit $visit): void
    {
        // The appointment row is locked and appointment_id is unique, so one confirmation makes one row.
        if ($visit->consultationType !== 'ONLINE' || Consultation::query()->where('appointment_id', $visit->appointmentId)->exists()) {
            return;
        }
        $consultation = new Consultation;
        $consultation->forceFill([
            'appointment_id' => $visit->appointmentId,
            'doctor_profile_id' => $visit->doctorProfileId,
            'patient_profile_id' => $visit->patientProfileId,
            'clinic_location_id' => null,
            'consultation_type' => 'ONLINE',
            'status' => ConsultationStatus::Scheduled,
        ])->save();
        $room = $this->rooms->open($consultation->id, $this->config->joinOpens($visit->startsAt), $this->config->joinCloses($visit->endsAt));
        $consultation->forceFill(['video_room_id' => $room])->save();
        $this->audit->record('consultations.scheduled', 'consultation', $consultation->id, ['appointment_id' => $visit->appointmentId], system: true);
    }

    public function moved(AppointmentVisit $visit): void
    {
        $consultation = Consultation::query()->where('appointment_id', $visit->appointmentId)->lockForUpdate()->first();
        if ($consultation !== null) {
            $this->rooms->reschedule($consultation->id, $this->config->joinOpens($visit->startsAt), $this->config->joinCloses($visit->endsAt));
        }
    }

    public function closed(string $appointmentId): void
    {
        $consultation = Consultation::query()->where('appointment_id', $appointmentId)->lockForUpdate()->first();
        // A COMPLETED consultation is history; an IN_PROGRESS one cannot be here (its appointment cannot be cancelled or be a no-show).
        if ($consultation === null || in_array($consultation->status, [ConsultationStatus::Completed, ConsultationStatus::Cancelled], true)) {
            return;
        }
        $consultation->forceFill(['status' => ConsultationStatus::Cancelled])->save();
        $this->rooms->end($consultation->id);
        $this->audit->record('consultations.cancelled', 'consultation', $consultation->id, ['appointment_id' => $appointmentId], system: true);
    }

    public function awaitsEnd(string $appointmentId): bool
    {
        return Consultation::query()->where('appointment_id', $appointmentId)->where('status', '<>', ConsultationStatus::Completed)->exists();
    }
}
