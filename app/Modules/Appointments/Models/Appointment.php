<?php

namespace App\Modules\Appointments\Models;

use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Appointments\Enums\PaymentChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * An appointment (database-schema.md §9). The overlap constraint prevents double booking; status changes go through AppointmentStateMachine only.
 *
 * @property string $id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $reference_code
 * @property string $patient_profile_id
 * @property string $doctor_profile_id
 * @property string|null $clinic_location_id
 * @property string $status
 * @property string $payer_type
 * @property int $fee_amount
 * @property string $currency
 * @property string $timezone
 * @property string $consultation_type
 * @property int $version
 * @property array<string, int>|null $policy_snapshot
 * @property CarbonImmutable|null $free_cancel_until
 * @property CarbonImmutable|null $confirm_by
 */
class Appointment extends Model
{
    use HasUuids;

    protected $guarded = ['*'];

    public function freeCancellationHours(): int
    {
        return (int) ($this->policy_snapshot['free_cancellation_hours'] ?? config('appointments.policy_defaults.free_cancellation_hours'));
    }

    /**
     * The last moment of a patient's free cancel or paid move at this start (D-22), never later than a cutoff kept by an acceptance made
     * after it had passed (D-22b). The `needs_rescheduling` right (D-22a) is separate and not limited by this.
     */
    public function freeCancelUntil(?CarbonImmutable $startsAt = null): CarbonImmutable
    {
        $until = ($startsAt ?? $this->starts_at)->subHours($this->freeCancellationHours());

        return $this->free_cancel_until === null ? $until : $until->min($this->free_cancel_until);
    }

    /** The history reason of a booking that ended because its payment came too late for the clinic's open hour (HAG-169). */
    public const PAID_TOO_LATE = 'APPROVAL_TOO_LATE';

    /**
     * Why an EXPIRED booking of a clinic that approves by hand ended: it waited and was not answered (`confirm_by` is kept), or its payment
     * came too late for the clinic to answer. Null for every other booking.
     *
     * @return 'CLINIC_DID_NOT_ANSWER'|'PAYMENT_TOO_LATE_FOR_CLINIC'|null
     */
    public static function expiryReason(AppointmentStatus $status, bool $waited, bool $paidTooLate): ?string
    {
        return match (true) {
            $status !== AppointmentStatus::Expired => null,
            $waited => 'CLINIC_DID_NOT_ANSWER',
            $paidTooLate => 'PAYMENT_TOO_LATE_FOR_CLINIC',
            default => null,
        };
    }

    private ?\stdClass $accepted = null;

    public function forgetPaymentChoice(): void
    {
        $this->accepted = null;
    }

    /** To be paid at the clinic (booking fees increment 7): no money was taken, so nothing can be refunded. */
    public function paysAtClinic(): bool
    {
        return $this->accepted()->payment_choice === PaymentChoice::Clinic->value;
    }

    /** Only the reservation fee was paid online (booking fees increment 8): the rest is due at the clinic. */
    public function paysReservationFeeOnly(): bool
    {
        return $this->accepted()->payment_choice === PaymentChoice::ReservationFee->value;
    }

    /** Booked under accepted terms (increment 5): what the clinic or doctor cancels returns all of the money. */
    public function hasTerms(): bool
    {
        return $this->accepted()->online_due !== null;
    }

    /**
     * The accepted terms that decide what goes back (booking fees increment 10). Null for a booking without them, or accepted before they
     * said so: it keeps the refund outcome it was promised.
     *
     * @return array{online_due: int, reservation_fee: int, rule: string, noshow_refund_percent: int, late_grace_minutes: int}|null
     */
    public function refundTerms(): ?array
    {
        $terms = $this->accepted();

        return $terms->noshow_refund_percent === null ? null : [
            'online_due' => (int) $terms->online_due,
            'reservation_fee' => (int) $terms->reservation_fee,
            'rule' => (string) $terms->cancellation_rule,
            'noshow_refund_percent' => (int) $terms->noshow_refund_percent,
            'late_grace_minutes' => (int) $terms->late_grace_minutes,
        ];
    }

    /**
     * The terms as accepted when booking, all null when none were; CLINIC once a clinic manager waived the reservation fee (increment 12).
     * Read once per instance; the waiver calls forgetPaymentChoice() after it writes.
     */
    private function accepted(): \stdClass
    {
        if ($this->accepted === null) {
            $columns = ['payment_choice', 'source', 'online_due', 'reservation_fee', 'cancellation_rule', 'noshow_refund_percent', 'late_grace_minutes'];
            $terms = DB::table('appointment_terms')->where('appointment_terms.appointment_id', $this->id)
                ->leftJoin('reservation_fee_waivers', fn (JoinClause $join) => $join->on('reservation_fee_waivers.appointment_id', '=', 'appointment_terms.appointment_id')
                    ->where('source', 'STAFF'))
                ->first($columns) ?? (object) array_fill_keys($columns, null);
            if ($terms->source !== null) {
                $terms->payment_choice = PaymentChoice::Clinic->value;
            }
            $this->accepted = $terms;
        }

        return $this->accepted;
    }

    /** What `free_cancel_until` becomes if a proposed time is accepted now (D-22b): a passed cutoff of an unflagged paid booking stays. */
    public function freeCancelUntilKeptOnAccept(): ?CarbonImmutable
    {
        $closed = $this->fee_amount > 0 && ! $this->getAttribute('needs_rescheduling') && CarbonImmutable::now()->gt($this->freeCancelUntil());

        return $closed ? $this->freeCancelUntil() : $this->free_cancel_until;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'checked_in_at' => 'immutable_datetime',
            'free_cancel_until' => 'immutable_datetime',
            'confirm_by' => 'immutable_datetime',
            'rescheduled_from_starts_at' => 'immutable_datetime',
            'policy_snapshot' => 'array',
            'needs_rescheduling' => 'boolean',
            'fee_amount' => 'integer',
            'reschedule_count' => 'integer',
            'version' => 'integer',
        ];
    }
}
