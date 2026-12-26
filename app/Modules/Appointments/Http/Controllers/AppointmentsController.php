<?php

namespace App\Modules\Appointments\Http\Controllers;

use App\Modules\Appointments\Enums\CancellationReason;
use App\Modules\Appointments\Enums\FeeWaiverReason;
use App\Modules\Appointments\Enums\PaymentChoice;
use App\Modules\Appointments\Http\Requests\AnswerBookingRequest;
use App\Modules\Appointments\Http\Requests\AnswerRescheduleProposalRequest;
use App\Modules\Appointments\Http\Requests\AwaitingAnswerRequest;
use App\Modules\Appointments\Http\Requests\BookAppointmentRequest;
use App\Modules\Appointments\Http\Requests\CancelAppointmentRequest;
use App\Modules\Appointments\Http\Requests\CompleteAppointmentRequest;
use App\Modules\Appointments\Http\Requests\HandleAppointmentRequest;
use App\Modules\Appointments\Http\Requests\ListAppointmentsRequest;
use App\Modules\Appointments\Http\Requests\ProposeRescheduleRequest;
use App\Modules\Appointments\Http\Requests\RescheduleAppointmentRequest;
use App\Modules\Appointments\Http\Requests\WaiveFeeRequest;
use App\Modules\Appointments\Http\Resources\AppointmentDetailResource;
use App\Modules\Appointments\Http\Resources\AppointmentResource;
use App\Modules\Appointments\Http\Resources\AwaitingAnswerResource;
use App\Modules\Appointments\Models\Appointment;
use App\Modules\Appointments\Services\AppointmentActions;
use App\Modules\Appointments\Services\AppointmentBooking;
use App\Modules\Appointments\Services\AppointmentReader;
use App\Modules\Appointments\Services\AppointmentRescheduling;
use App\Modules\Appointments\Services\AwaitingAnswers;
use App\Modules\Appointments\Services\RescheduleProposals;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Appointments (increment 6.1, api-specification.md §2.8). In-person, self-pay or HMO. The server decides the patient, time and fee from the
 * hold; PostgreSQL refuses a double booking. No payment is taken yet.
 */
final class AppointmentsController
{
    public function __construct(
        private readonly AppointmentBooking $booking,
        private readonly AppointmentActions $actions,
        private readonly AppointmentReader $reader,
        private readonly AppointmentRescheduling $rescheduling,
        private readonly RescheduleProposals $proposals,
        private readonly AwaitingAnswers $awaiting,
    ) {}

    /**
     * List appointments.
     *
     * Your own and your dependants' by default; `as=doctor` for your own as a doctor; `as=clinic&clinic_id=` for the locations you work at.
     * Cursor pages of 20.
     */
    public function index(ListAppointmentsRequest $request): JsonResponse
    {
        $page = $this->reader->list($this->user($request), $request->validated());

        return ApiResponse::success(
            AppointmentResource::collection($this->reader->present($this->user($request), array_values($page->items()))),
            ['next_cursor' => $page->nextCursor()?->encode()],
        );
    }

    /**
     * The bookings that wait for your answer.
     *
     * Across every clinic you work at: the locations where your membership holds `appointments.approve`, without your own bookings or those
     * of people you act for, and only before their deadline. `count` stops at 100; `appointments` are the first 20 by `confirm_by`. A page
     * that needs only the numbers sends `rows=0`, which reads no patient. 403 for a role that cannot answer bookings; a caller with no such
     * membership gets 0.
     */
    public function awaitingAnswer(AwaitingAnswerRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $found = $this->awaiting->for($user, $request->boolean('rows', true));
        if ($found['rows'] !== null) {
            $found['rows'] = $this->reader->present($user, $found['rows']);
        }

        return ApiResponse::success(new AwaitingAnswerResource($found));
    }

    /** One appointment, with its status history and the actions open to you. */
    public function show(Request $request, string $id): JsonResponse
    {
        abort_unless($this->user($request)->can('appointments.view'), 403);
        $appointment = $this->reader->find($this->user($request), $id);

        return ApiResponse::success(new AppointmentDetailResource($this->reader->detail($this->user($request), $appointment, withCancellationPreview: true)));
    }

    /**
     * Book an appointment from your hold.
     *
     * Needs an `Idempotency-Key`. With `accepted_terms`, `409 INVALID_STATE_TRANSITION` with reason_code `terms_changed` when the terms are
     * no longer those, and nothing is booked: read them again and retry with a new key. Without `accepted_terms`, at a clinic with booking
     * rules of its own (while clinic booking settings are switched on): reason_code `update_required`, nothing booked and the hold kept. A priced self-pay appointment is PENDING_PAYMENT and the time stays held until `hold_expires_at`; a free
     * one is CONFIRMED, or PENDING_CONFIRMATION until `confirm_by` when the accepted terms say `approval_mode` MANUAL; a paid one then waits for the
     * clinic the same way once the payment is verified, and is not confirmed until the clinic approves it. An HMO appointment is CONFIRMED at once with coverage PENDING (`coverage` on the single read): the clinic checks it
     * before or at the visit, and no answer cancels the visit. With `payment_choice` `CLINIC` (and terms that offer it) a priced self-pay
     * appointment is booked like a free one, unpaid; 422 on `payment_choice` when the terms do not offer it, or the patient or account has
     * too many upcoming appointments to pay at the clinic. With `RESERVATION_FEE` (same conditions) only the deductible reservation fee is
     * paid online: PENDING_PAYMENT until exactly that is captured, and the rest is `due_at_clinic`. 422 when the account or patient has too many upcoming HMO appointments, or
     * when the card, the doctor or the clinic cannot be used for this visit (reason_code `membership_not_found`, `membership_retired`,
     * `membership_pending_organization`, `membership_not_valid_on_date`, `hmo_not_accepted`, `clinic_not_accredited`, or `hmo_not_on_register`:
     * the regulator's register does not list the HMO). `409 SLOT_UNAVAILABLE` when the hold ended or was used, or the time was taken or changed; `409 CONCURRENT_MODIFICATION`
     * when the time was busy: retry with the same key.
     */
    public function store(BookAppointmentRequest $request): JsonResponse
    {
        $appointment = $this->booking->book((string) $request->validated('reservation_id'), $this->user($request), $request->validated('hmo_membership_id'),
            $request->validated('accepted_terms'), PaymentChoice::from((string) $request->validated('payment_choice', PaymentChoice::FullOnline->value)));

        return $this->respond($request, $appointment, 201);
    }

    /**
     * Cancel an appointment.
     *
     * Needs an `Idempotency-Key`. Records `refund_eligibility` from the rules in force at booking; a patient cancel before the start of an
     * appointment flagged `needs_rescheduling` is `FULL` even after the free-cancel window. After the window, a booking whose accepted
     * terms carry refund rules keeps the reservation fee and asks to refund the rest (`PARTIAL`); what the clinic or doctor cancels
     * asks to refund everything. `409 INVALID_STATE_TRANSITION` for an
     * appointment that can no longer be cancelled; a patient cannot cancel once it has started or they are checked in (reason_code
     * `patient_cancel_closed`). Send `expected_refund_eligibility` and `expected_refund_by_itself` to cancel only if the outcome is still the one shown; otherwise
     * reason_code `refund_changed` and nothing changes: read the appointment again, show the new outcome, and retry with a new key.
     * A clinic member or doctor whose own visit this is, or that of someone they act for, cancels as the patient: 403 for a clinic or
     * doctor reason.
     */
    public function cancel(CancelAppointmentRequest $request, string $id): JsonResponse
    {
        $expected = $request->validated();

        return $this->respond($request, $this->actions->cancel($id, $this->user($request), CancellationReason::from((string) $request->validated('reason')),
            array_key_exists('expected_refund_eligibility', $expected) ? $expected['expected_refund_eligibility'] : false,
            array_key_exists('expected_refund_by_itself', $expected) ? $request->boolean('expected_refund_by_itself') : null));
    }

    /**
     * Move an appointment to another time.
     *
     * Needs an `Idempotency-Key` and your new hold from POST /availability/holds. The patient or guardian only; a CONFIRMED appointment
     * before its start; the same doctor, service and fee, so no money moves. A paid appointment can be moved only while it could still
     * be cancelled for free, or while it is flagged `needs_rescheduling`; the move clears the flag, and the new time follows the normal
     * rules. An HMO visit is never refused over its HMO: it stays CONFIRMED and coverage goes back to PENDING for the clinic, or stays as
     * it was once the patient agreed to pay. A booking the clinic approved by hand cannot be moved by the patient (reason_code
     * `reschedule_needs_approval`), also while it is flagged `needs_rescheduling`: the clinic proposes a new time, or cancel and book again. A booking with nothing paid online (free, or
     * to be paid at the clinic) is refused (`reschedule_terms_changed`) when for the new time the clinic no longer offers that way to pay or
     * approves by hand. Any refusal leaves the appointment as it was.
     */
    public function reschedule(RescheduleAppointmentRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->rescheduling->reschedule($id, (string) $request->validated('reservation_id'), $this->user($request)));
    }

    /**
     * Propose a new time (clinic or doctor).
     *
     * Needs an `Idempotency-Key`. Nothing moves until the patient or guardian accepts. The time is held up to 24 hours, less for a near
     * time, so that others can still book it if there is no answer. CONFIRMED appointments before their start; the same doctor, service and fee; one open proposal per
     * appointment (reason_code `proposal_open`). 403 for the clinic or doctor of their own visit, or that of someone they act for.
     */
    public function propose(ProposeRescheduleRequest $request, string $id): JsonResponse
    {
        return $this->detail($request, $this->proposals->propose($id, (string) $request->validated('slot_id'), $this->user($request)), 201);
    }

    /**
     * Accept a proposed time (patient or guardian).
     *
     * Needs an `Idempotency-Key`. Moves the appointment as a reschedule does, also inside the free-cancel window. A cutoff that had already
     * passed on an unflagged paid appointment stays passed after the move; otherwise the new time follows the normal cancel rules. `409 SLOT_UNAVAILABLE` when the time can no longer be given; reason_code `proposal_closed` when it was
     * withdrawn, declined, replaced or has expired, or the proposer no longer has access. Any refusal leaves the appointment as it was.
     */
    public function acceptProposal(AnswerRescheduleProposalRequest $request, string $id, string $proposalId): JsonResponse
    {
        return $this->detail($request, $this->proposals->accept($id, $proposalId, $this->user($request)));
    }

    /** Decline a proposed time (patient or guardian). Needs an `Idempotency-Key`. The appointment does not change. */
    public function declineProposal(AnswerRescheduleProposalRequest $request, string $id, string $proposalId): JsonResponse
    {
        return $this->detail($request, $this->proposals->decline($id, $proposalId, $this->user($request)));
    }

    /** Withdraw a proposed time (clinic or doctor). Needs an `Idempotency-Key`. The appointment does not change. */
    public function withdrawProposal(AnswerRescheduleProposalRequest $request, string $id, string $proposalId): JsonResponse
    {
        return $this->detail($request, $this->proposals->withdraw($id, $proposalId, $this->user($request)));
    }

    /**
     * Approve a booking that waits for the clinic (clinic or doctor).
     *
     * Needs an `Idempotency-Key`. PENDING_CONFIRMATION becomes CONFIRMED and the patient is told. `409 INVALID_STATE_TRANSITION` with
     * reason_code `not_waiting_approval` (already answered, cancelled or expired; `errors.current_status` is the status now) or
     * `approval_deadline_passed`; `409 CONCURRENT_MODIFICATION`: retry with the same key. 404 without standing at the appointment, 403 when
     * the caller can see it but may not answer it.
     */
    public function approve(AnswerBookingRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->approve($id, $this->user($request)));
    }

    /**
     * Decline a booking that waits for the clinic (clinic or doctor).
     *
     * Needs an `Idempotency-Key`. The booking is CANCELLED with `cancellation_reason` BOOKING_DECLINED, the time is released and the patient
     * is told. Refusals as for approve.
     */
    public function decline(AnswerBookingRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->decline($id, $this->user($request)));
    }

    /**
     * Waive the reservation fee (the clinic manager of the location).
     *
     * Needs an `Idempotency-Key`. Only for a PENDING_PAYMENT booking that pays its reservation fee alone online (`payment_choice`
     * `RESERVATION_FEE`), while its time is held: it becomes CONFIRMED with nothing paid online and the whole consultation fee in
     * `due_at_clinic`, and an open payment is closed (money that still arrives is returned in full by Finance). It cannot be withdrawn.
     * 404 while clinic booking settings are not switched on, or without standing; 403 without `appointments.waive_fee` at the location,
     * or for your own booking or that of someone you act for. `409 INVALID_STATE_TRANSITION` with reason_code `already_waived`,
     * `not_awaiting_payment`, `hold_expired`, `appointment_started` or `nothing_to_waive`; `409 CONCURRENT_MODIFICATION`: retry with the
     * same key.
     */
    public function waiveFee(WaiveFeeRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->waiveFee($id, $this->user($request), FeeWaiverReason::from((string) $request->validated('reason_code'))));
    }

    /** Record that the patient has arrived (clinic or doctor, on the day). Needs an `Idempotency-Key`. */
    public function checkIn(HandleAppointmentRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->checkIn($id, $this->user($request)));
    }

    /**
     * Record a no-show (clinic or doctor), only after the late grace period of the booking. Where its accepted terms return money for a
     * missed visit, a refund request (`PATIENT_NO_SHOW`) is opened for Finance. Not yet for an online visit (409 reason_code
     * `join_not_proven`). Needs an `Idempotency-Key`.
     */
    public function noShow(HandleAppointmentRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->noShow($id, $this->user($request)));
    }

    /**
     * Mark the visit completed (the treating doctor, or clinic staff of its location).
     *
     * Needs an `Idempotency-Key`. Only from CHECKED_IN or IN_PROGRESS; it sets COMPLETED once, tells the patient, and starts the doctor's payout
     * hold from this moment. Send `expected_status` (the status you last saw) to act only if it is still that. `409 INVALID_STATE_TRANSITION`
     * with reason_code `end_consultation` (an online visit is completed by ending its consultation), `not_completable` (CONFIRMED, CANCELLED, NO_SHOW, COMPLETED and the rest; `errors.current_status` is the status now) or
     * `appointment_status_changed` (the expected status differs; nothing changed); `409 CONCURRENT_MODIFICATION`: retry with the same key.
     * 404 when the caller has no standing at the appointment, 403 when they can see it but may not complete it.
     */
    public function complete(CompleteAppointmentRequest $request, string $id): JsonResponse
    {
        return $this->respond($request, $this->actions->complete($id, $this->user($request), $request->validated('expected_status')));
    }

    private function detail(Request $request, Appointment $appointment, int $status = 200): JsonResponse
    {
        return ApiResponse::success(new AppointmentDetailResource($this->reader->detail($this->user($request), $appointment->refresh())), status: $status);
    }

    private function respond(Request $request, Appointment $appointment, int $status = 200): JsonResponse
    {
        return ApiResponse::success(new AppointmentResource($this->reader->present($this->user($request), [$appointment->refresh()])[0]), status: $status);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
