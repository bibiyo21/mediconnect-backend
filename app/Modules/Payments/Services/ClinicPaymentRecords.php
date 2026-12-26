<?php

namespace App\Modules\Payments\Services;

use App\Modules\Appointments\Contracts\ClinicPayments;
use App\Modules\Appointments\Contracts\PayableAppointments;
use App\Modules\Appointments\DTOs\ClinicVisit;
use App\Modules\Appointments\DTOs\PayableAppointment;
use App\Modules\Appointments\Enums\AppointmentStatus;
use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Payments\Exceptions\ClinicPaymentRefused;
use App\Modules\Payments\Exceptions\PaymentBusy;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Users\Models\User;
use App\Shared\Database\LockTimeoutTransaction;
use App\Shared\Enums\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money the patient paid at the clinic. The clinic states it; nothing is collected from anyone here. Two kinds: an HMO visit the HMO did
 * not cover (7C, HAG-93), one record a visit, on which the platform charges its commission at the rate in force when the visit was
 * completed; and the desk part of a self-pay visit under accepted terms (booking fees increment 13), in as many part-payments as it takes
 * and never more than is due, with no commission while that is undecided (owner question Q2).
 * Lock order: holds, appointment, clinic payment. Recording and voiding both take the appointment lock, so they never cross.
 */
final class ClinicPaymentRecords implements ClinicPayments
{
    public const PERMISSION = 'payments.record_clinic';

    public const METHODS = ['CASH', 'CARD', 'BANK_TRANSFER', 'OTHER'];

    public function __construct(
        private readonly PayableAppointments $appointments,
        private readonly ClinicAccess $clinics,
        private readonly CommissionRules $commissions,
        private readonly ClinicCommissionLedger $ledger,
        private readonly PaymentNotices $notices,
        private readonly RecordsAudit $audit,
        private readonly BookableSlots $slots,
    ) {}

    public function recorded(string $appointmentId): ?array
    {
        $rows = DB::table('clinic_payments')->where('appointment_id', $appointmentId)->whereNull('voided_at')->orderBy('recorded_at')->orderBy('id')
            ->get(['id', 'amount_collected', 'currency', 'method', 'reference', 'recorded_at']);
        $last = $rows->last();
        if ($last === null) {
            return null;
        }
        $at = fn (string $time) => CarbonImmutable::parse($time)->utc()->toIso8601ZuluString();

        return [
            'amount_collected' => (int) $rows->sum('amount_collected'), 'currency' => (string) $last->currency, 'recorded_at' => $at((string) $last->recorded_at),
            'entries' => array_values($rows->map(fn (\stdClass $r) => ['id' => (string) $r->id, 'amount_collected' => (int) $r->amount_collected,
                'method' => $r->method, 'reference' => $r->reference, 'recorded_at' => $at((string) $r->recorded_at)])->all()),
        ];
    }

    public function desk(array $appointmentIds): array
    {
        if ($appointmentIds === []) {
            return [];
        }
        $discounts = DB::table('clinic_discounts')->whereIn('appointment_id', $appointmentIds)->whereNull('voided_at')
            ->selectRaw('appointment_id, NULL::bigint AS collected, amount AS discounted');
        $rows = DB::table('clinic_payments')->whereIn('appointment_id', $appointmentIds)->where('kind', 'SELF_PAY')->whereNull('voided_at')
            ->groupBy('appointment_id')->selectRaw('appointment_id, sum(amount_collected)::bigint AS collected, NULL::bigint AS discounted')
            ->unionAll($discounts)->get();
        $desk = [];
        foreach ($rows as $row) {
            $desk[(string) $row->appointment_id] ??= ['collected' => null, 'discounted' => null];
            foreach (['collected', 'discounted'] as $what) {
                if ($row->{$what} !== null) {
                    $desk[(string) $row->appointment_id][$what] = (int) $row->{$what};
                }
            }
        }

        return $desk;
    }

    public function lawfulDiscount(string $appointmentId): ?array
    {
        $row = DB::table('clinic_discounts')->where('appointment_id', $appointmentId)->whereNull('voided_at')->first(['id', 'kind', 'amount', 'currency', 'recorded_at']);

        return $row === null ? null : ['id' => (string) $row->id, 'kind' => (string) $row->kind, 'amount' => (int) $row->amount, 'currency' => (string) $row->currency,
            'recorded_at' => CarbonImmutable::parse((string) $row->recorded_at)->utc()->toIso8601ZuluString()];
    }

    public function deskActions(User $user, string $appointmentId): array
    {
        // Runs on every appointment detail read: stop before loading visit, coverage and location facts when the answer is already no.
        if (! $user->can(self::PERMISSION)) {
            return [];
        }
        $appointment = $this->appointments->find($appointmentId);
        if ($appointment?->status !== AppointmentStatus::Completed) {
            return [];
        }
        $visit = $this->appointments->clinicVisit($appointmentId);
        if ($visit === null || $visit->locationId === null || ! $this->clinics->memberAllowsAtLocation($user, self::PERMISSION, $visit->locationId)) {
            return [];
        }

        return [
            ...($this->refusal($user, $appointment, $visit) === null ? ['record_clinic_payment'] : []),
            ...($visit->deskDue !== null && $this->discountRefusal($user, $appointment, $visit) === null ? ['record_lawful_discount'] : []),
        ];
    }

    /** @return \stdClass the record, with `shows_commission` for this caller */
    public function record(User $user, string $appointmentId, int $collected, ?string $shortfall, ?string $method = null, ?string $reference = null, ?int $expectedBalance = null): \stdClass
    {
        // Judged before any lock, so a stranger can neither wait on nor hold the appointment.
        $this->authorize($user, $appointmentId);

        try {
            $id = $this->locked(function () use ($user, $appointmentId, $collected, $shortfall, $method, $reference, $expectedBalance) {
                $appointment = $this->appointments->lock($appointmentId) ?? abort(404, 'Appointment not found.');
                $visit = $this->authorize($user, $appointmentId);
                if (($refusal = $this->refusal($user, $appointment, $visit, $expectedBalance)) !== null) {
                    throw $refusal;
                }
                $desk = $visit->deskDue;
                $desk === null ? $this->assertAmount($collected, $appointment->feeAmount, $shortfall)
                    // The appointment is locked, so this balance holds until the record is written.
                    : $this->assertDeskPayment($collected, $this->balance($appointmentId, $desk), $shortfall, $method);
                $kind = $desk === null ? 'HMO_FALLBACK' : 'SELF_PAY';
                $due = $desk ?? $appointment->feeAmount;
                // Every check above held, so these are set.
                $completedAt = $visit->completedAt ?? abort(409);
                $clinicId = (string) $visit->clinicId;
                // Commission on self-pay money taken at the desk is undecided (Q2): none is charged.
                $rule = $desk === null ? $this->commissions->resolve($appointment, $appointment->currency, $completedAt) : null;
                $commission = $desk === null ? CommissionRules::commissionOn($collected, $rule) : 0;
                $id = (string) Str::uuid7();
                DB::table('clinic_payments')->insert([
                    'id' => $id, 'appointment_id' => $appointmentId, 'clinic_id' => $clinicId, 'clinic_location_id' => $visit->locationId,
                    'kind' => $kind, 'method' => $method, 'reference' => $reference,
                    'doctor_profile_id' => $appointment->doctorProfileId, 'amount_due' => $due, 'amount_collected' => $collected,
                    'currency' => $appointment->currency, 'shortfall_reason' => $shortfall, 'platform_commission_id' => $rule?->id,
                    'scope_type' => $rule?->scope_type, 'rate_basis_points' => $rule?->rate_basis_points, 'fixed_amount' => $rule?->fixed_amount,
                    'commission_amount' => $commission, 'visit_completed_at' => $completedAt, 'recorded_by' => $user->id, 'recorded_at' => now(),
                ]);
                $this->ledger->charge($id, $clinicId, $commission, $appointment->currency);
                $this->audit->record('clinic_payments.recorded', 'clinic_payment', $id, [
                    'appointment_id' => $appointmentId, ...array_filter(['kind' => $desk === null ? null : $kind, 'method' => $method]), 'amount_due' => $due, 'amount_collected' => $collected,
                    'commission_amount' => $commission, 'shortfall_reason' => $shortfall,
                ], clinicId: $clinicId);
                $this->notices->visitUpdated($appointmentId);

                return $id;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'uq_clinic_payments_one_live') ? $this->alreadyRecorded() : $e;
        }

        return $this->view($user, $id);
    }

    /** Finance takes a wrong record back: the whole commission is reversed and the clinic may record the visit again. */
    public function void(User $staff, string $id, string $reason): \stdClass
    {
        $seen = DB::table('clinic_payments')->where('id', $id)->first(['appointment_id']) ?? abort(404, 'Clinic payment not found.');

        $this->locked(function () use ($staff, $id, $reason, $seen) {
            $this->appointments->lock($seen->appointment_id);
            $row = DB::table('clinic_payments')->where('id', $id)->lockForUpdate()->first() ?? abort(404, 'Clinic payment not found.');
            $this->assertNotInvolved($staff, $row);
            if ($row->voided_at !== null) {
                throw new ClinicPaymentRefused('already_voided', 'This record was already voided.');
            }
            DB::table('clinic_payments')->where('id', $id)->update(['voided_at' => now(), 'voided_by' => $staff->id, 'void_reason' => $reason]);
            $this->ledger->reverse($id, $row->clinic_id);
            $this->audit->record('clinic_payments.voided', 'clinic_payment', $id, [
                'appointment_id' => $row->appointment_id, 'amount_collected' => (int) $row->amount_collected,
                'commission_amount' => (int) $row->commission_amount, 'void_reason' => $reason,
            ], clinicId: $row->clinic_id);
            $this->notices->visitUpdated($row->appointment_id);
        });

        return $this->view($staff, $id);
    }

    /**
     * The discount the law gives a senior citizen or a person with disability, off what a completed self-pay visit still owes (booking
     * fees increment 14). The amount is what staff entered: the server calculates no legal percentage. It is not a payment.
     */
    public function discount(User $user, string $appointmentId, string $kind, int $amount): \stdClass
    {
        abort_unless($this->slots->bookingSettingsEnabled(), 404);
        $this->authorize($user, $appointmentId);

        try {
            $id = $this->locked(function () use ($user, $appointmentId, $kind, $amount) {
                $appointment = $this->appointments->lock($appointmentId) ?? abort(404, 'Appointment not found.');
                $visit = $this->authorize($user, $appointmentId);
                if (($refusal = $this->discountRefusal($user, $appointment, $visit)) !== null) {
                    throw $refusal;
                }
                if ($amount > $this->balance($appointmentId, (int) $visit->deskDue)) {
                    throw ValidationException::withMessages(['amount' => ['Record no more than is still due.']]);
                }
                $id = (string) Str::uuid7();
                DB::table('clinic_discounts')->insert(['id' => $id, 'appointment_id' => $appointmentId, 'clinic_id' => (string) $visit->clinicId,
                    'clinic_location_id' => $visit->locationId, 'kind' => $kind, 'amount' => $amount, 'currency' => $appointment->currency,
                    'recorded_by' => $user->id, 'recorded_at' => now()]);
                $this->audit->record('clinic_discounts.recorded', 'clinic_discount', $id,
                    ['appointment_id' => $appointmentId, 'kind' => $kind, 'amount' => $amount, 'id_checked' => true], clinicId: (string) $visit->clinicId);
                $this->notices->visitUpdated($appointmentId);

                return $id;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'uq_clinic_discounts_one_live') ? $this->alreadyDiscounted() : $e;
        }

        return DB::table('clinic_discounts')->where('id', $id)->first() ?? abort(404);
    }

    /** Finance takes a wrong discount back: the rest rises again and the clinic may record it anew. */
    public function voidDiscount(User $staff, string $id, string $reason): \stdClass
    {
        $seen = DB::table('clinic_discounts')->where('id', $id)->first(['appointment_id']) ?? abort(404, 'Lawful discount not found.');

        $this->locked(function () use ($staff, $id, $reason, $seen) {
            $this->appointments->lock($seen->appointment_id);
            $row = DB::table('clinic_discounts')->where('id', $id)->lockForUpdate()->first() ?? abort(404, 'Lawful discount not found.');
            $this->assertNotInvolved($staff, $row);
            if ($row->voided_at !== null) {
                throw new ClinicPaymentRefused('already_voided', 'This record was already voided.');
            }
            DB::table('clinic_discounts')->where('id', $id)->update(['voided_at' => now(), 'voided_by' => $staff->id, 'void_reason' => $reason]);
            $this->audit->record('clinic_discounts.voided', 'clinic_discount', $id,
                ['appointment_id' => $row->appointment_id, 'amount' => (int) $row->amount, 'void_reason' => $reason], clinicId: $row->clinic_id);
            $this->notices->visitUpdated($row->appointment_id);
        });

        return DB::table('clinic_discounts')->where('id', $id)->first() ?? abort(404);
    }

    /** Whoever voids a desk record is no part of the visit, the clinic or the money. */
    private function assertNotInvolved(User $staff, \stdClass $row): void
    {
        if ($row->recorded_by === $staff->id || in_array($row->clinic_id, $this->clinics->memberClinicIds($staff), true)
            || $this->appointments->isProvider($staff, $row->appointment_id) || in_array($staff->id, $this->appointments->patientUserIds($row->appointment_id), true)
            || $this->appointments->bookedBy($row->appointment_id) === $staff->id) {
            throw new ClinicPaymentRefused('conflict_of_interest', 'Someone else must void this record: you are part of the visit, the clinic or the money.', ErrorCode::Forbidden);
        }
    }

    /** What the visit still owes at the clinic, under the appointment lock where it decides a write. */
    private function balance(string $appointmentId, int $due): int
    {
        $desk = $this->desk([$appointmentId])[$appointmentId] ?? ['collected' => 0, 'discounted' => 0];

        return $due - (int) $desk['collected'] - (int) $desk['discounted'];
    }

    private function discountRefusal(User $user, PayableAppointment $appointment, ClinicVisit $visit): ?ClinicPaymentRefused
    {
        return match (true) {
            $this->ownMoney($user, $appointment, $visit) => new ClinicPaymentRefused('conflict_of_interest', 'Somebody else must record a discount on your own visit.', ErrorCode::Forbidden),
            $visit->deskDue === null => new ClinicPaymentRefused('no_desk_balance', 'Only a self-pay visit booked under the clinic\'s terms can take a lawful discount.'),
            $visit->completedAt === null => new ClinicPaymentRefused('visit_not_completed', 'Complete the visit before recording a discount.'),
            $visit->deskDue <= 0 => new ClinicPaymentRefused('nothing_to_pay', 'Nothing is due at the clinic for this visit.'),
            $this->lawfulDiscount($appointment->id) !== null => $this->alreadyDiscounted(),
            $this->balance($appointment->id, $visit->deskDue) <= 0 => new ClinicPaymentRefused('nothing_to_pay', 'Nothing is left to pay at the clinic for this visit.'),
            default => null,
        };
    }

    private function alreadyDiscounted(): ClinicPaymentRefused
    {
        return new ClinicPaymentRefused('already_recorded', 'A lawful discount is already recorded for this visit.');
    }

    private function ownMoney(User $user, PayableAppointment $appointment, ClinicVisit $visit): bool
    {
        return $visit->bookedByUserId === $user->id || in_array($user->id, $this->appointments->patientUserIds($appointment->id), true);
    }

    /** 404 without any standing at the appointment, 403 with standing but without the permission at its location. No global role passes. */
    private function authorize(User $user, string $appointmentId): ClinicVisit
    {
        $visit = $this->appointments->clinicVisit($appointmentId);
        if ($visit !== null && $visit->locationId !== null && $this->clinics->memberAllowsAtLocation($user, self::PERMISSION, $visit->locationId)) {
            return $visit;
        }
        $known = $this->appointments->knows($user, $appointmentId);
        abort($known ? 403 : 404, $known ? 'You are not allowed to do this.' : 'Appointment not found.');
    }

    private function refusal(User $user, PayableAppointment $appointment, ClinicVisit $visit, ?int $expectedBalance = null): ?ClinicPaymentRefused
    {
        return match (true) {
            $this->ownMoney($user, $appointment, $visit) => new ClinicPaymentRefused('conflict_of_interest', 'Somebody else must record your own payment.', ErrorCode::Forbidden),
            $visit->deskDue !== null => $this->deskRefusal($appointment->id, $visit, $visit->deskDue, $expectedBalance),
            ! $visit->selfPayAtClinic => new ClinicPaymentRefused('not_self_pay_at_clinic', 'This visit is not an HMO visit the patient pays for at the clinic.'),
            ! $visit->selfPayConsented => new ClinicPaymentRefused('consent_missing', 'The patient has not agreed in the app to pay for this visit.'),
            $visit->completedAt === null => new ClinicPaymentRefused('visit_not_completed', 'Complete the visit before recording the payment.'),
            $appointment->feeAmount <= 0 => new ClinicPaymentRefused('nothing_to_pay', 'This visit has no fee.'),
            $this->live($appointment->id) !== null => $this->alreadyRecorded(),
            default => null,
        };
    }

    private function deskRefusal(string $appointmentId, ClinicVisit $visit, int $due, ?int $expectedBalance): ?ClinicPaymentRefused
    {
        if ($visit->completedAt === null) {
            return new ClinicPaymentRefused('visit_not_completed', 'Complete the visit before recording the payment.');
        }
        if ($due <= 0) {
            return new ClinicPaymentRefused('nothing_to_pay', 'Nothing is due at the clinic for this visit.');
        }
        $balance = $this->balance($appointmentId, $due);

        return match (true) {
            $expectedBalance !== null && $expectedBalance !== max(0, $balance) => new ClinicPaymentRefused('balance_changed', 'What is still due at the clinic has changed. Nothing was recorded; check the visit and try again.'),
            $balance <= 0 => new ClinicPaymentRefused('already_recorded', 'Everything due at the clinic is already recorded.'),
            default => null,
        };
    }

    private function assertDeskPayment(int $collected, int $balance, ?string $shortfall, ?string $method): void
    {
        $error = match (true) {
            $collected <= 0 => ['amount_collected' => ['Record what was collected.']],
            $collected > $balance => ['amount_collected' => ['Record no more than is still due.']],
            $shortfall !== null => ['shortfall_reason' => ['A part-payment needs no reason: the rest stays due.']],
            $method === null => ['method' => ['Say how it was paid.']],
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages($error);
        }
    }

    private function alreadyRecorded(): ClinicPaymentRefused
    {
        return new ClinicPaymentRefused('already_recorded', 'A payment is already recorded for this visit.');
    }

    private function assertAmount(int $collected, int $due, ?string $shortfall): void
    {
        $error = match (true) {
            $collected > $due => ['amount_collected' => ['The patient agreed to pay the fee shown; record no more than that.']],
            $collected < $due && $shortfall === null => ['shortfall_reason' => ['Say why less than the fee was collected.']],
            $collected === $due && $shortfall !== null => ['shortfall_reason' => ['The whole fee was collected: give no reason.']],
            $shortfall !== null && ($shortfall === 'NOT_COLLECTED') !== ($collected === 0) => ['shortfall_reason' => ['Use NOT_COLLECTED when, and only when, nothing was collected.']],
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages($error);
        }
    }

    private function live(string $appointmentId): ?\stdClass
    {
        return DB::table('clinic_payments')->where('appointment_id', $appointmentId)->where('kind', 'HMO_FALLBACK')->whereNull('voided_at')->first();
    }

    private function view(User $user, string $id): \stdClass
    {
        $row = DB::table('clinic_payments')->where('id', $id)->first() ?? abort(404, 'Clinic payment not found.');
        // Clinic staff record money but do not see what the platform charges (payments.view, at this location or global).
        $row->shows_commission = $this->clinics->allowsAtLocation($user, 'payments.view', $row->clinic_location_id);

        return $row;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        try {
            return LockTimeoutTransaction::run((int) config('appointments.lock_timeout_ms'), $work);
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '40P01'], true)) {
                throw new PaymentBusy;
            }
            throw $e;
        }
    }
}
