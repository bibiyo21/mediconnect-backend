<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Administration\Contracts\Settings;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\DTOs\BookableSlot;
use App\Modules\Scheduling\DTOs\BookingPolicy;
use App\Modules\Scheduling\Exceptions\SlotUnavailable;
use App\Modules\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BookableSlotsService implements BookableSlots
{
    public function __construct(private readonly SlotHolds $holds, private readonly SchedulingPolicies $policies, private readonly Settings $settings,
        private readonly AnswerDeadlines $deadlines) {}

    public function lockForBooking(string $slotId, ?CarbonImmutable $at = null): BookableSlot
    {
        return $this->slot($slotId, $at, lock: true);
    }

    public function describe(string $slotId, ?CarbonImmutable $at = null): BookableSlot
    {
        return $this->slot($slotId, $at, lock: false);
    }

    public function bookingSettingsEnabled(): bool
    {
        return $this->settings->get(self::SWITCH) === true;
    }

    public function bookingPolicy(BookableSlot $slot, ?CarbonImmutable $at = null): ?BookingPolicy
    {
        if (! $this->bookingSettingsEnabled()) {
            return null;
        }
        // Settings are a location's or a service mode's: a pair that does not match would give another clinic's.
        DB::table('doctor_service_modes')->where('id', $slot->serviceModeId)->where('doctor_profile_id', $slot->doctorProfileId)
            ->where('clinic_location_id', $slot->clinicLocationId)->exists() || throw new SlotUnavailable;

        return $this->policies->bookingPolicy($slot->doctorProfileId, $slot->clinicLocationId, $slot->serviceModeId, $at);
    }

    public function clinicHasOwnRules(BookableSlot $slot, CarbonImmutable $at): bool
    {
        return $this->bookingSettingsEnabled() && $this->policies->clinicHasOwnRules($slot->doctorProfileId, $slot->clinicLocationId, $slot->serviceModeId, $at);
    }

    private function slot(string $slotId, ?CarbonImmutable $at, bool $lock): BookableSlot
    {
        $slot = DB::table('doctor_availability_slots')->where('id', $slotId)->when($lock, fn ($q) => $q->lockForUpdate())->first() ?? throw new SlotUnavailable;
        // Only a booking that is refused counts as a rejected double booking, not a read of the terms (review book5 A-3).
        $this->holds->assertStillOffered($slot, CarbonImmutable::now(), countRejection: $lock);

        $row = DB::table('doctor_service_modes as m')->join('doctor_services as ds', 'ds.id', '=', 'm.doctor_service_id')
            ->leftJoin('clinic_locations as l', 'l.id', '=', 'm.clinic_location_id')
            ->where('m.id', $slot->doctor_service_mode_id)->where('m.status', 'ACTIVE')->where('ds.status', 'ACTIVE')
            ->first(['ds.id as service_id', 'ds.is_follow_up', 'ds.consultation_type', 'ds.fee_amount', 'ds.currency', 'l.timezone']) ?? throw new SlotUnavailable;
        $policy = $this->policies->resolve((string) $slot->doctor_profile_id, $slot->clinic_location_id, (string) $slot->doctor_service_mode_id, $at);

        $rules = [];
        foreach (['free_cancellation_hours', 'late_grace_minutes', 'noshow_refund_percent', 'doctor_cancel_refund_percent', 'confirmation_hold_hours', 'min_booking_notice_minutes'] as $field) {
            $rules[$field] = $policy[$field] === null ? null : (int) $policy[$field];
        }

        return new BookableSlot(
            (string) $slot->id, (string) $slot->doctor_profile_id, $slot->clinic_location_id, (string) $slot->doctor_service_mode_id,
            (string) $row->service_id, (string) $row->consultation_type,
            CarbonImmutable::parse((string) $slot->starts_at)->utc(), CarbonImmutable::parse((string) $slot->ends_at)->utc(),
            (string) ($row->timezone ?? config('mediconnect.timezone')), (int) $row->fee_amount, (string) $row->currency, $rules, (bool) $row->is_follow_up
        );
    }

    public function answerDeadline(string $doctorProfileId, ?string $clinicLocationId, CarbonImmutable $from, CarbonImmutable $startsAt, int $holdHours, int $noticeMinutes): ?CarbonImmutable
    {
        $latest = $startsAt->subMinutes($noticeMinutes);
        $opened = $clinicLocationId === null ? $from->addMinutes(AnswerDeadlines::OPEN_MINUTES)
            : ($this->deadlines->openedFor($doctorProfileId, [$clinicLocationId], $from, $latest)[$clinicLocationId] ?? null);
        if ($opened === null || $opened->gt($latest)) {
            return null;
        }

        return $from->addHours($holdHours)->max($opened)->min($latest)->startOfSecond();
    }

    public function holdForProposal(string $slotId, string $patientProfileId, string $appointmentId, User $actor, CarbonImmutable $notAfter, CarbonImmutable $currentStartsAt): array
    {
        $hold = $this->holds->hold($slotId, $patientProfileId, $actor, appointmentId: $appointmentId, notAfter: $notAfter, currentStartsAt: $currentStartsAt);

        return ['id' => $hold['id'], 'expires_at' => $hold['expires_at']];
    }

    public function markBooked(string $slotId): void
    {
        $this->setStatus([$slotId], ['OPEN', 'HELD'], 'BOOKED');
    }

    public function reclaim(string $doctorProfileId, string $serviceModeId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): ?string
    {
        $slot = DB::table('doctor_availability_slots')->where('doctor_profile_id', $doctorProfileId)->where('doctor_service_mode_id', $serviceModeId)
            ->where('starts_at', $startsAt)->where('ends_at', $endsAt)->where('slot_kind', 'APPOINTMENT')->lockForUpdate()->first();
        if ($slot === null) {
            return null;
        }
        try {
            // Nobody is being turned away from a booking here, so it does not count as a double-booking rejection.
            $this->holds->assertStillOffered($slot, CarbonImmutable::now(), countRejection: false);
        } catch (SlotUnavailable) {
            return null;
        }
        $held = DB::table('appointment_slot_reservations')->where('doctor_profile_id', $doctorProfileId)->where('status', 'ACTIVE')->where('expires_at', '>', CarbonImmutable::now())
            ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();

        return $held ? null : (string) $slot->id;
    }

    public function holdExtensionMinutes(string $doctorProfileId, ?string $clinicLocationId, string $serviceModeId): int
    {
        return (int) $this->policies->resolve($doctorProfileId, $clinicLocationId, $serviceModeId)['reservation_max_extension_minutes'];
    }

    public function release(array $slotIds): void
    {
        if ($slotIds === []) {
            return;
        }
        $live = array_map(fn (AppointmentStatus $s) => $s->value, AppointmentStatus::live());
        DB::table('doctor_availability_slots')->whereIn('id', $slotIds)->whereIn('status', ['HELD', 'BOOKED'])
            ->whereNotExists(fn ($q) => $q->from('appointment_slot_reservations')->whereColumn('doctor_availability_slot_id', 'doctor_availability_slots.id')->where('status', 'ACTIVE'))
            ->whereNotExists(fn ($q) => $q->from('appointments')->whereColumn('doctor_availability_slot_id', 'doctor_availability_slots.id')->whereIn('status', $live))
            ->update(['status' => 'OPEN', 'updated_at' => now()]);
        $this->bump($slotIds);
    }

    /**
     * @param  list<string>  $slotIds
     * @param  list<string>  $from
     */
    private function setStatus(array $slotIds, array $from, string $to): void
    {
        DB::table('doctor_availability_slots')->whereIn('id', $slotIds)->whereIn('status', $from)->update(['status' => $to, 'updated_at' => now()]);
        $this->bump($slotIds);
    }

    /** @param list<string> $slotIds */
    private function bump(array $slotIds): void
    {
        foreach (DB::table('doctor_availability_slots')->whereIn('id', $slotIds)->distinct()->pluck('doctor_profile_id') as $doctor) {
            DB::afterCommit(fn () => AvailabilityCache::bump((string) $doctor));
        }
    }
}
