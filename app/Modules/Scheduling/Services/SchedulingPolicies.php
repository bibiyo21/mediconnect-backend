<?php

namespace App\Modules\Scheduling\Services;

use App\Modules\Scheduling\DTOs\BookingPolicy;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Booking rules (architecture.md §8.1), resolved field by field: the most
 * specific policy in force that sets a value wins (service mode → doctor →
 * clinic location → platform). D-22 fields may stay null (not decided).
 *
 * @phpstan-type Settings array{approval_mode: string|null, pay_at_clinic: bool|null, desk_methods: list<string>|null, cancellation_rule: string|null,
 *     reservation_fee_type: string|null, reservation_fee_amount: int|null, reservation_fee_basis_points: int|null, reservation_fee_deductible: bool|null,
 *     followup_rule: string|null, followup_basis_points: int|null, followup_applies_to: string|null, followup_scope: string|null, followup_window_days: int|null,
 *     free_cancellation_hours: int|null}
 */
final class SchedulingPolicies
{
    public const FIELDS = [
        'min_booking_notice_minutes', 'max_advance_booking_days', 'allow_same_day', 'reservation_hold_minutes',
        'reservation_max_extension_minutes', 'confirmation_hold_hours', 'late_grace_minutes', 'free_cancellation_hours',
        'noshow_refund_percent', 'doctor_cancel_refund_percent', 'availability_horizon_days',
    ];

    /** Must be set by the platform policy; the rest may be null until decided (D-22). */
    public const REQUIRED = ['min_booking_notice_minutes', 'max_advance_booking_days', 'allow_same_day', 'reservation_hold_minutes', 'reservation_max_extension_minutes', 'confirmation_hold_hours', 'availability_horizon_days'];

    /** @return array<string, int|bool|null> */
    public function resolve(string $doctorProfileId, ?string $clinicLocationId = null, ?string $serviceModeId = null, ?DateTimeInterface $at = null): array
    {
        $resolved = array_fill_keys(self::FIELDS, null);
        foreach ($this->rows($doctorProfileId, $clinicLocationId, $serviceModeId, $at) as $row) {
            foreach (self::FIELDS as $field) {
                if ($resolved[$field] === null && $row->{$field} !== null) {
                    $resolved[$field] = $field === 'allow_same_day' ? (bool) $row->{$field} : (int) $row->{$field};
                }
            }
        }
        foreach (self::REQUIRED as $field) {
            if ($resolved[$field] === null) {
                throw new LogicException("No platform scheduling policy sets {$field}; seed SchedulingPolicySeeder.");
            }
        }

        return $resolved;
    }

    /**
     * The booking, reservation fee and follow-up settings (booking-fees-design.md section 7). A single setting comes from the most specific
     * level that sets it; each the reservation fee and the follow-up rule each come whole from the most specific level that sets them, never mixed.
     * The free cancellation hours here are the ones of the row that sets a DEADLINE rule (the clinic's own, else that row's), else null;
     * resolve() reads `free_cancellation_hours` field by field and never the clinic's. Null means no level says anything: today's behaviour.
     * Bookings read these only through `BookableSlots::bookingPolicy()`, while the platform switch is on.
     *
     * @return Settings
     */
    public function bookingRules(string $doctorProfileId, ?string $clinicLocationId = null, ?string $serviceModeId = null, ?DateTimeInterface $at = null): array
    {
        return $this->bookingPolicy($doctorProfileId, $clinicLocationId, $serviceModeId, $at)->rules;
    }

    /** bookingRules() with the ids of the rows in force. The caller checks that the location and the service mode belong together. */
    public function bookingPolicy(string $doctorProfileId, ?string $clinicLocationId = null, ?string $serviceModeId = null, ?DateTimeInterface $at = null): BookingPolicy
    {
        $rows = $this->rows($doctorProfileId, $clinicLocationId, $serviceModeId, $at);

        // The same "first row that sets it" as settings().
        $followup = array_find($rows, fn (stdClass $row) => $row->followup_rule !== null);

        return new BookingPolicy(self::settings($rows), array_map(fn (stdClass $row) => (string) $row->id, $rows), $followup === null ? null : (string) $followup->id);
    }

    /**
     * bookingRules() of one scope a clinic writes, with `$proposed` in place of that scope's own row. A proposed scope is always the most
     * specific one asked about (a location is asked without a doctor), so its row goes first.
     *
     * @param  array<string, mixed>|null  $proposed  the settings by name, one not given is not set; null = the saved ones
     * @return Settings
     */
    public function bookingRulesOf(string $scopeType, ?string $doctorProfileId, string $clinicLocationId, ?string $serviceModeId, ?array $proposed): array
    {
        $rows = $this->rows($doctorProfileId, $clinicLocationId, $serviceModeId, null);
        if ($proposed !== null) {
            $rows = array_values(array_filter($rows, fn (stdClass $row) => $row->scope_type !== $scopeType));
            array_unshift($rows, (object) [...self::settings([]), ...$proposed, 'booking_cancellation_hours' => null]);
        }

        return self::settings($rows);
    }

    /**
     * The booking settings of these rows, most specific first, by the rules of bookingRules(). One row gives that row's own settings.
     *
     * @param  list<stdClass>  $rows
     * @return Settings
     */
    public static function settings(array $rows): array
    {
        $first = function (string $field) use ($rows): ?stdClass {
            foreach ($rows as $row) {
                if ($row->{$field} !== null) {
                    return $row;
                }
            }

            return null;
        };
        $payAtClinic = $first('pay_at_clinic')?->pay_at_clinic;
        $deskMethods = $first('desk_methods')?->desk_methods;
        $fee = $first('reservation_fee_type');
        $followup = $first('followup_rule');
        $cancellation = $first('cancellation_rule');
        $int = fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'approval_mode' => $first('approval_mode')?->approval_mode,
            'pay_at_clinic' => $payAtClinic === null ? null : (bool) $payAtClinic,
            // A PostgreSQL array of plain codes, such as {CASH,CARD}; already a list when the row was read as JSON.
            'desk_methods' => is_string($deskMethods) ? explode(',', trim($deskMethods, '{}')) : $deskMethods,
            'cancellation_rule' => $cancellation?->cancellation_rule,
            'reservation_fee_type' => $fee?->reservation_fee_type,
            'reservation_fee_amount' => $int($fee?->reservation_fee_amount),
            'reservation_fee_basis_points' => $int($fee?->reservation_fee_basis_points),
            'reservation_fee_deductible' => $fee?->reservation_fee_deductible === null ? null : (bool) $fee->reservation_fee_deductible,
            'followup_rule' => $followup?->followup_rule,
            'followup_basis_points' => $int($followup?->followup_basis_points),
            'followup_applies_to' => $followup?->followup_applies_to,
            'followup_scope' => $followup?->followup_scope,
            'followup_window_days' => $int($followup?->followup_window_days),
            // A deadline and its hours are one row's: another level's hours never move a clinic's deadline.
            'free_cancellation_hours' => $cancellation?->cancellation_rule === 'DEADLINE'
                ? $int($cancellation->booking_cancellation_hours ?? $cancellation->free_cancellation_hours ?? null) : null,
        ];
    }

    /**
     * True when the clinic has set a rule of its own on how this visit is booked or paid: its location or the service mode has a row in
     * force with one of them. The accepted desk methods alone are not such a rule.
     */
    public function clinicHasOwnRules(string $doctorProfileId, ?string $clinicLocationId, ?string $serviceModeId, ?DateTimeInterface $at = null): bool
    {
        return array_any($this->rows($doctorProfileId, $clinicLocationId, $serviceModeId, $at), fn (stdClass $row) => in_array($row->scope_type, ['CLINIC_LOCATION', 'SERVICE_MODE'], true)
            && ($row->approval_mode !== null || $row->pay_at_clinic !== null || $row->cancellation_rule !== null || $row->reservation_fee_type !== null || $row->followup_rule !== null));
    }

    /**
     * The row in force at each level that applies, most specific first.
     *
     * @return list<stdClass>
     */
    private function rows(?string $doctorProfileId, ?string $clinicLocationId, ?string $serviceModeId, ?DateTimeInterface $at): array
    {
        $at ??= now();
        $scopes = array_filter([
            ['SERVICE_MODE', $serviceModeId],
            ['DOCTOR', $doctorProfileId],
            ['CLINIC_LOCATION', $clinicLocationId],
            ['PLATFORM', null],
        ], fn (array $s) => $s[0] === 'PLATFORM' || $s[1] !== null);

        $rows = [];
        foreach ($scopes as [$type, $id]) {
            $row = DB::table('scheduling_policies')->where('scope_type', $type)
                ->when($id === null, fn ($q) => $q->whereNull('scope_id'), fn ($q) => $q->where('scope_id', $id))
                ->where('effective_from', '<=', $at)
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $at))
                ->orderByDesc('effective_from')->first();
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
