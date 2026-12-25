<?php

namespace App\Modules\Appointments\Services;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Users\Models\User;
use App\Shared\Database\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The bookings that wait for a clinic member's answer, across every clinic they work at (review admin-approval, answer 3): the locations
 * where their membership holds `appointments.approve`, never a booking of their own, of someone they act for or that they made, and only while the deadline
 * has not passed. The doctor's own capacity is not counted here: it is a membership of a location that this answers for.
 */
final class AwaitingAnswers
{
    /** The count stops here; more than this reads as "100 or more". */
    private const MOST = 100;

    private const ROWS = 20;

    public function __construct(
        private readonly AppointmentAccess $access,
        private readonly ClinicAccess $clinics,
        private readonly DatabaseClock $clock,
    ) {}

    /**
     * @param  bool  $withRows  false reads no booking row, so no patient either
     * @return array{count: int, nearest_confirm_by: CarbonImmutable|null, rows: list<Appointment>|null}
     */
    public function for(User $user, bool $withRows): array
    {
        $locations = $this->clinics->memberLocationIds($user, 'appointments.approve');
        if ($locations === []) {
            return ['count' => 0, 'nearest_confirm_by' => null, 'rows' => $withRows ? [] : null];
        }
        $waiting = Appointment::query()->where('status', AppointmentStatus::PendingConfirmation->value)->where('confirm_by', '>', $this->clock->now())
            ->whereIn('clinic_location_id', $locations)->whereNotIn('patient_profile_id', $this->access->patientProfileIds($user))
            ->where('booked_by_user_id', '!=', $user->id);

        $first = (clone $waiting)->select('confirm_by')->orderBy('confirm_by')->limit(self::MOST)->toBase();
        /** @var object{waiting: int|string, nearest: string|null} $totals */
        $totals = DB::query()->fromSub($first, 'w')->selectRaw('count(*) AS waiting, min(confirm_by) AS nearest')->first();

        return [
            'count' => (int) $totals->waiting,
            'nearest_confirm_by' => $totals->nearest === null ? null : CarbonImmutable::parse($totals->nearest)->utc(),
            'rows' => $withRows ? array_values($waiting->orderBy('confirm_by')->orderBy('id')->limit(self::ROWS)->get()->all()) : null,
        ];
    }
}
