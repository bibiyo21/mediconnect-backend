<?php

namespace App\Shared\OpenApi;

use App\Shared\Enums\ErrorCode;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Support\Facades\Route;

/**
 * Publishes the §23 error envelope as the `ErrorEnvelope` schema (with the optional `reason_code`) and attaches
 * the business errors Scramble cannot infer from code (409 and domain 422) to the routes named below. Scramble
 * already documents the generic 401, 403, 422 and 429 from middleware and form requests.
 */
final class DocumentsErrorEnvelope
{
    /** Domain refusals of POST /presence/check-in, in the order the rules are checked. */
    private const CHECK_IN_REASONS = 'doctor_not_active, location_not_active, no_assignment, no_service_mode, clinic_closed, closed_holiday, outside_hours';

    /**
     * Every reason_code the API sends today (presence, Phase 5). Add a code here when another module starts sending one.
     *
     * @var list<string>
     */
    private const REASON_CODES = [
        'doctor_not_active', 'location_not_active', 'no_assignment', 'no_service_mode', 'clinic_closed', 'closed_holiday', 'outside_hours',
        'open_session', 'not_checked_in', 'invalid_transition', 'change_in_progress',
        // Doctor check-out (Phase 5, 5.8-1): the blocks that refuse it.
        'in_progress', 'interrupted', 'called',
        // Walk-in registration (Phase 5, 5.5a).
        'doctor_not_active', 'location_not_active', 'remote_registration_off', 'mobile_not_verified', 'doctor_unavailable', 'doctor_checked_out', 'no_walkin_hours_today',
        'paused', 'closed', 'cutoff_passed', 'clinic_closed_today', 'live_entries_per_patient', 'patients_per_account_per_day',
        // Walk-in queue operations (Phase 5, 5.6-2).
        'on_break', 'unavailable', 'checked_out', 'not_today', 'appointment', 'hold', 'no_doctor', 'other_queue', 'previous_day',
        // Queue close and transfer (Phase 5, 5.8-2): the doctor is checked in at the location; the cutoff of a target queue is `cutoff_passed` (listed above).
        'doctor_checked_in',
        // Appointment check-in and no-show (Phase 6, 6.1).
        'not_appointment_day', 'within_grace',
        // A patient's cancel after the start or after check-in (6.1).
        'patient_cancel_closed',
        // A cancel whose refund outcome no longer matches expected_refund_eligibility.
        'refund_changed',
        // Rescheduling an appointment (6.3).
        'reschedule_patient_only', 'reschedule_not_confirmed', 'reschedule_started', 'reschedule_window_closed', 'reschedule_other_patient', 'reschedule_other_service', 'reschedule_price_differs',
        // Booking terms, clinic approval and a move against the clinic's rules (booking fees increments 5 to 7).
        'terms_changed', 'update_required', 'not_waiting_approval', 'approval_deadline_passed', 'reschedule_needs_approval', 'reschedule_terms_changed',
        // A staff waiver of the reservation fee (increment 12).
        'already_waived', 'appointment_started', 'nothing_to_waive',
        // Completing a visit and recording a no-show.
        'appointment_status_changed', 'not_completable', 'end_consultation', 'too_early', 'join_not_proven',
        // Proposed new times (D-22b).
        'proposal_open', 'proposal_closed', 'proposal_provider_only',
        // Starting a payment (6.2).
        'not_awaiting_payment', 'hold_expired', 'payment_in_progress',
        // Paid at the clinic (7C).
        'not_self_pay_at_clinic', 'consent_missing', 'visit_not_completed', 'nothing_to_pay', 'already_recorded', 'already_voided',
        // HMO coverage and cards (7B-1).
        'coverage_already_decided', 'coverage_closed', 'coverage_not_failed', 'fee_changed', 'membership_in_use', 'membership_retired', 'membership_not_valid_on_date', 'membership_pending_organization', 'hmo_not_accepted', 'clinic_not_accredited', 'loa_reference_required',
        // Register import (7A-2).
        'import_closed', 'nothing_to_decide', 'record_invalid', 'organization_changed', 'review_incomplete', 'import_stale', 'import_outdated', 'import_date_differs',
        // The rest of the HMO directory, cards, acceptance and accreditation (HmoReasonCodesContractTest keeps this list complete).
        'not_found', 'busy', 'visit_moved', 'expected_starts_at_required', 'conflict_of_interest', 'hmo_not_on_register', 'hmo_not_verified', 'hmo_merged', 'invalid_name', 'invalid_period', 'plan_not_found', 'plan_code_conflict',
        'membership_not_found', 'membership_exists', 'membership_limit', 'principal_not_found', 'relationship_required',
        'submission_not_found', 'submission_already_decided', 'open_submission_limit', 'daily_submission_limit', 'matches_existing_hmo',
        'source_required', 'alias_conflict', 'alias_names_another_hmo', 'duplicate_already_reviewed', 'same_hmo', 'destination_not_found', 'destination_not_active', 'destination_not_verified', 'destination_not_on_register', 'source_already_merged',
        'version_required', 'file_too_large', 'malware_detected', 'scanner_unavailable',
        'doctor_not_verified', 'not_assigned', 'acceptance_exists', 'acceptance_closed', 'acceptance_already_decided', 'open_acceptance_limit', 'daily_acceptance_limit',
        'accreditation_exists', 'accreditation_closed', 'accreditation_already_decided', 'open_accreditation_limit', 'daily_accreditation_limit', 'documents_required', 'document_limit', 'document_not_available',
    ];

    /** Business refusals of the walk-in routes, by operation (path suffix and method). */
    private const WALK_IN_409 = [
        'POST walk-ins' => 'QUEUE_NOT_STARTED (the doctor has not checked in; patient app only), REGISTRATION_NOT_ALLOWED (reason_code: remote_registration_off, mobile_not_verified, doctor_unavailable, doctor_checked_out, no_walkin_hours_today, doctor_not_active, location_not_active), QUEUE_CLOSED (reason_code: paused, closed, cutoff_passed, clinic_closed_today), QUEUE_FULL (patient app), CAPACITY_OVERRIDE_REQUIRED (staff and doctor: errors.current and errors.capacity; resend with capacity_override), ENTRY_ALREADY_LIVE (errors.entry_id), DAILY_LIMIT_REACHED (reason_code: live_entries_per_patient or patients_per_account_per_day; errors.limit), LATE_RISK_ACK_REQUIRED (send acknowledge_late_risk), CONCURRENT_MODIFICATION (retry with the same key: it is released). Reuse the Idempotency-Key only for a retry of the same body: any other 4xx is replayed for 48 hours.',
        'POST walk-ins/{id}/arrive' => 'INVALID_STATE_TRANSITION: the entry is not REGISTERED (errors.status is its current status), or CONCURRENT_MODIFICATION (retry).',
        'POST walk-ins/{id}/cancel' => 'INVALID_STATE_TRANSITION: only a REGISTERED, WAITING or SKIPPED entry can be cancelled (errors.status is its current status), or CONCURRENT_MODIFICATION (retry).',
        'POST walk-ins/queues/{id}/pause' => 'INVALID_STATE_TRANSITION: only an OPEN queue can be paused (errors.status), or CONCURRENT_MODIFICATION (retry).',
        'POST walk-ins/queues/{id}/close' => 'INVALID_STATE_TRANSITION (reason_code doctor_checked_in while the doctor is checked in at the location; errors.status when the queue is already CLOSED), ACTIVE_CONSULTATION (reason_code called or in_progress, errors.entry_id: a CALLED or IN_CONSULTATION entry), or CONCURRENT_MODIFICATION (retry with a NEW key). 422 (errors.dispositions) when a live entry has no disposition, or a guest is given CANCEL_WITH_NOTICE.',
        'POST walk-ins/{id}/transfer' => 'INVALID_STATE_TRANSITION (the entry is not REGISTERED or WAITING; errors.status), DOCTOR_NOT_AVAILABLE (reason_code checked_out, no_assignment or no_doctor: the target doctor), REGISTRATION_NOT_ALLOWED (reason_code: doctor_not_active, location_not_active, no_walkin_hours_today, doctor_unavailable or doctor_checked_out: the target is not taking walk-ins), QUEUE_CLOSED (reason_code paused, closed, cutoff_passed, clinic_closed_today or not_today: the target is not open today), ENTRY_ALREADY_LIVE (errors.entry_id: the patient already holds a place in the target), CAPACITY_OVERRIDE_REQUIRED (send over_capacity_ack), or CONCURRENT_MODIFICATION (retry with a NEW key). A target the caller cannot see is 404.',
        'POST walk-ins/queues/{id}/open' => 'INVALID_STATE_TRANSITION: only a PAUSED queue can be reopened; a closed queue stays closed (errors.status), or CONCURRENT_MODIFICATION (retry).',
        'POST walk-ins/queues/{id}/call-next' => 'DOCTOR_NOT_AVAILABLE (reason_code: on_break, unavailable, not_checked_in, checked_out, doctor_not_active, location_not_active, no_assignment, no_doctor: the queue has no doctor), QUEUE_CLOSED (reason_code: closed, not_today), ENTRY_ALREADY_CALLED (errors.entry_id), DOCTOR_ALREADY_CALLING (reason_code: other_queue, previous_day; no ids), QUEUE_EMPTY, APPOINTMENT_WINDOW_PROTECTED (reason_code: appointment or hold; errors.blocked_until), or CONCURRENT_MODIFICATION (retry with a NEW key). Call-next never overrides a protected window. Any 4xx answer is replayed for 48 hours for the same key, so send a NEW Idempotency-Key for each attempt.',
        'POST walk-ins/{id}/call' => 'INVALID_STATE_TRANSITION (the entry is not WAITING; errors.status), NOT_NEXT_IN_ORDER, DOCTOR_NOT_AVAILABLE (reason_code: on_break, unavailable, not_checked_in, checked_out, doctor_not_active, location_not_active, no_assignment, no_doctor), QUEUE_CLOSED (reason_code: closed, not_today), ENTRY_ALREADY_CALLED (errors.entry_id), DOCTOR_ALREADY_CALLING (reason_code: other_queue, previous_day; no ids), APPOINTMENT_WINDOW_PROTECTED (reason_code: appointment or hold; errors.blocked_until; a triaged patient can pass it with override_reason_code), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'POST walk-ins/{id}/recall' => 'INVALID_STATE_TRANSITION (the entry is not CALLED; errors.status), QUEUE_CLOSED (reason_code: closed or not_today), RECALL_LIMIT_REACHED (nothing changes by itself afterwards), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'POST walk-ins/{id}/skip' => 'INVALID_STATE_TRANSITION: only a CALLED entry can be skipped (errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'POST walk-ins/{id}/no-show' => 'INVALID_STATE_TRANSITION: a SKIPPED entry, or a CALLED one once the recall limit is reached (errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'POST walk-ins/{id}/return' => 'INVALID_STATE_TRANSITION (the entry is not SKIPPED; errors.status), QUEUE_CLOSED (reason_code: closed or not_today), ENTRY_ALREADY_LIVE (errors.entry_id), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'POST walk-ins/{id}/priority' => 'INVALID_STATE_TRANSITION: only a WAITING or SKIPPED entry of a guest whose data was not purged can be given a new priority (errors.status), QUEUE_CLOSED (reason_code: closed or not_today), or CONCURRENT_MODIFICATION (retry with a NEW key).',
        'PATCH clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy' => 'INVALID_STATE_TRANSITION: the assignment has ended.',
    ];

    /** Walk-in operations that answer 404 for a missing record or one the caller has no standing at. */
    public const WALK_IN_404 = ['GET walk-ins/{id}', 'POST walk-ins/{id}/arrive', 'POST walk-ins/queues/{id}/close', 'POST walk-ins/{id}/transfer', 'POST walk-ins/{id}/cancel', 'POST walk-ins/queues/{id}/pause', 'POST walk-ins/queues/{id}/open',
        'POST walk-ins/queues/{id}/call-next', 'POST walk-ins/{id}/call', 'POST walk-ins/{id}/recall', 'POST walk-ins/{id}/skip', 'POST walk-ins/{id}/no-show', 'POST walk-ins/{id}/return', 'POST walk-ins/{id}/priority',
        'GET clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy', 'PATCH clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy'];

    /** Operations that need an Idempotency-Key header (the `idempotent` middleware): 400 when it is missing. */
    public const WALK_IN_IDEMPOTENT = ['POST walk-ins', 'POST walk-ins/{id}/arrive', 'POST walk-ins/{id}/cancel',
        'POST walk-ins/queues/{id}/call-next', 'POST walk-ins/{id}/call', 'POST walk-ins/{id}/recall', 'POST walk-ins/{id}/skip', 'POST walk-ins/{id}/no-show', 'POST walk-ins/{id}/return', 'POST walk-ins/{id}/priority',
        'POST walk-ins/queues/{id}/close', 'POST walk-ins/{id}/transfer'];

    /** The consultation writes that take a 404 or 403 and an Idempotency-Key (5.7). */
    private const CONSULTATION_WRITES = ['POST consultations/{id}/start', 'POST consultations/{id}/end', 'POST consultations/{id}/interrupt',
        'POST consultations/{id}/resume', 'POST walk-ins/{id}/complete'];

    /** Consultation refusals (Phase 5, 5.7), by operation. The reason codes are the presence and queue ones already in REASON_CODES. */
    private const CONSULTATION_409 = [
        'POST consultations/{id}/start' => 'DOCTOR_NOT_AVAILABLE (reason_code: checked_out, on_break, unavailable, not_checked_in, no_assignment, doctor_not_active or location_not_active: the doctor is not stored IN at this location, or the doctor or location is not active), QUEUE_CLOSED (reason_code: closed or not_today), INVALID_STATE_TRANSITION (errors.status: the consultation or the entry is not in a state that allows the start), ACTIVE_CONSULTATION (the doctor already has a consultation in progress), or CONCURRENT_MODIFICATION (retry with a NEW key). An online consultation instead gives INVALID_STATE_TRANSITION with reason_code too_early or window_closed outside the joining times. A repeat of a start that already happened is a 200, not a 409. A doctor\'s own patient profile is refused with 403.',
        'POST consultations/{id}/end' => 'INVALID_STATE_TRANSITION (the consultation is not IN_PROGRESS or INTERRUPTED; errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key). Ending never refuses on presence. An online consultation cannot end before the booked start (reason_code before_start). A repeat of an end that already happened is a 200, not a 409.',
        'POST walk-ins/{id}/complete' => 'INVALID_STATE_TRANSITION (the consultation of this entry is not IN_PROGRESS or INTERRUPTED; errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key). The same rules as the consultation end.',
        'POST consultations/{id}/interrupt' => 'INVALID_STATE_TRANSITION (the consultation is not IN_PROGRESS; errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key). Never refused on presence. A repeat is a 200.',
        'POST consultations/{id}/resume' => 'DOCTOR_NOT_AVAILABLE (reason_code: checked_out, on_break, unavailable or not_checked_in: the doctor is not stored IN at this location; no_assignment, doctor_not_active or location_not_active: the doctor is no longer assigned, or the doctor or location is no longer active), QUEUE_CLOSED (reason_code: not_today: the walk-in queue is not today\'s), ACTIVE_CONSULTATION (another consultation of the doctor is in progress), INVALID_STATE_TRANSITION (errors.status), or CONCURRENT_MODIFICATION (retry with a NEW key). An online consultation instead gives INVALID_STATE_TRANSITION with reason_code window_closed once joining has closed. A repeat is a 200.',
    ];

    /** Appointment refusals (Phase 6, 6.1), by operation. */
    private const APPOINTMENT_409 = [
        'POST appointments' => 'SLOT_UNAVAILABLE: the hold ended or was already used, or the time was taken or changed. INVALID_STATE_TRANSITION (reason_code terms_changed: the accepted terms are no longer in force; or update_required: the clinic has booking rules of its own and no accepted_terms was sent; nothing was booked). CONCURRENT_MODIFICATION: the time was busy (retry with the same key: it is released).',
        'POST appointments/{id}/cancel' => 'INVALID_STATE_TRANSITION: the appointment can no longer be cancelled (reason_code patient_cancel_closed: a patient after the start or after check-in), or the refund outcome differs from expected_refund_eligibility (reason_code refund_changed: nothing was cancelled; send a new Idempotency-Key), or CONCURRENT_MODIFICATION (retry).',
        'POST appointments/{id}/reschedule' => 'INVALID_STATE_TRANSITION (reason_code reschedule_patient_only, reschedule_not_confirmed, reschedule_started, reschedule_window_closed, reschedule_other_patient, reschedule_other_service, reschedule_price_differs, reschedule_needs_approval or reschedule_terms_changed), SLOT_UNAVAILABLE (the new hold ended or was used, or the time was taken or changed), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/reschedule-proposals' => 'INVALID_STATE_TRANSITION (reason_code proposal_open, proposal_provider_only, reschedule_not_confirmed, reschedule_started, reschedule_other_service or reschedule_price_differs), SLOT_UNAVAILABLE (the time is taken, changed or too close to propose), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/reschedule-proposals/{proposalId}/accept' => 'INVALID_STATE_TRANSITION (reason_code reschedule_patient_only, proposal_closed, reschedule_not_confirmed, reschedule_started, reschedule_other_service or reschedule_price_differs), SLOT_UNAVAILABLE (the proposed time can no longer be given), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/reschedule-proposals/{proposalId}/decline' => 'INVALID_STATE_TRANSITION (reason_code reschedule_patient_only or proposal_closed), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/reschedule-proposals/{proposalId}/withdraw' => 'INVALID_STATE_TRANSITION (reason_code proposal_provider_only or proposal_closed), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/fee-waiver' => 'INVALID_STATE_TRANSITION (reason_code already_waived, not_awaiting_payment, hold_expired, appointment_started or nothing_to_waive, with errors.current_status), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/approve' => 'INVALID_STATE_TRANSITION (reason_code not_waiting_approval or approval_deadline_passed, both with errors.current_status), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/decline' => 'INVALID_STATE_TRANSITION (reason_code not_waiting_approval or approval_deadline_passed, both with errors.current_status), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/check-in' => 'INVALID_STATE_TRANSITION (the appointment is not CONFIRMED; reason_code not_appointment_day on another day), or CONCURRENT_MODIFICATION (retry).',
        'POST appointments/{id}/complete' => 'INVALID_STATE_TRANSITION (reason_code not_completable: the appointment is not CHECKED_IN or IN_PROGRESS, including a repeat after it is COMPLETED; reason_code appointment_status_changed: expected_status differs; reason_code end_consultation: an online visit is completed by ending its consultation; all carry errors.current_status), or CONCURRENT_MODIFICATION (retry with the same key).',
        'POST appointments/{id}/no-show' => 'INVALID_STATE_TRANSITION (the appointment is not CONFIRMED or CHECKED_IN; reason_code within_grace before the late grace ends; reason_code join_not_proven for an online visit, until joining is recorded), or CONCURRENT_MODIFICATION (retry).',
    ];

    /** HMO refusals by operation: 404 text, then 409 text (`1 =>` when only a 409 exists). The 403 comes from the route's own permission. */
    private const HMO_REFUSALS = [
        'POST admin/hmos/imports' => [1 => 'INVALID_STATE_TRANSITION (reason_code import_date_differs: this file is already uploaded with another publication date), or CONCURRENT_MODIFICATION (retry).'],
        'POST admin/hmos/imports/{id}/records/{recordId}/decision' => ['NOT_FOUND: no such import or row.', 'INVALID_STATE_TRANSITION (reason_code import_closed, nothing_to_decide, record_invalid or organization_changed: load the row again), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/imports/{id}/apply' => ['NOT_FOUND: no such import.', 'INVALID_STATE_TRANSITION (reason_code review_incomplete: a row is undecided or deferred; import_stale; import_outdated; import_closed), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'PATCH hmos/coverage-checks/{id}' => ['NOT_FOUND: no such check, or no authority at its location.', 'INVALID_STATE_TRANSITION (reason_code coverage_already_decided, coverage_closed, visit_moved, membership_retired, membership_not_valid_on_date, membership_pending_organization, hmo_not_accepted or clinic_not_accredited), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST hmos/coverage-checks/{id}/self-pay-consent' => ['NOT_FOUND: no such check, or it is not yours or your dependant\'s.', 'INVALID_STATE_TRANSITION (reason_code coverage_not_failed, coverage_closed or fee_changed), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'PATCH patients/me/hmo-memberships/{id}' => ['NOT_FOUND: not your or your dependant\'s live card.', 'INVALID_STATE_TRANSITION (reason_code membership_in_use: number, name, plan and dates are fixed while a visit\'s coverage is being checked or was confirmed; membership_exists), or CONCURRENT_MODIFICATION (retry).'],
        'POST patients/me/hmo-memberships' => ['NOT_FOUND: the patient is not you or your authorized dependant.', 'INVALID_STATE_TRANSITION (reason_code membership_exists, membership_limit, hmo_merged or submission_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'DELETE patients/me/hmo-memberships/{id}' => ['NOT_FOUND: not your or your dependant\'s live card.', 'CONCURRENT_MODIFICATION (retry).'],
        'GET patients/me/hmo-memberships' => ['NOT_FOUND: the patient asked for is not you or your authorized dependant.'],
        'POST hmos/submissions' => [1 => 'INVALID_STATE_TRANSITION (reason_code open_submission_limit), DAILY_LIMIT_REACHED (reason_code daily_submission_limit), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'GET hmos/{id}' => ['NOT_FOUND: no active, verified organization with this id.'],
        'GET hmos/{id}/plans' => ['NOT_FOUND: no active, verified organization with this id.'],
        'GET admin/hmos/{id}' => ['NOT_FOUND: no such organization.'],
        'POST admin/hmos' => [1 => 'CONCURRENT_MODIFICATION (retry with the same key).'],
        'PATCH admin/hmos/{id}' => ['NOT_FOUND: no such organization.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/{id}/aliases' => ['NOT_FOUND: no such organization.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged, alias_conflict or alias_names_another_hmo), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/{id}/merge' => ['NOT_FOUND: no such organization.', 'INVALID_STATE_TRANSITION (reason_code source_already_merged or plan_code_conflict), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'GET admin/hmos/{id}/plans' => ['NOT_FOUND: no such organization.'],
        'POST admin/hmos/{id}/plans' => ['NOT_FOUND: no such organization.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged or plan_code_conflict), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'PATCH admin/hmos/{id}/plans/{planId}' => ['NOT_FOUND: no such organization or plan.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged or plan_code_conflict), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/{id}/plans/{planId}/benefits' => ['NOT_FOUND: no such organization or plan.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'DELETE admin/hmos/{id}/plans/{planId}/benefits/{benefitId}' => ['NOT_FOUND: no such organization, plan or benefit.', 'INVALID_STATE_TRANSITION (reason_code hmo_merged), or CONCURRENT_MODIFICATION (retry).'],
        'POST admin/hmos/submissions/{id}/approve' => ['NOT_FOUND: no such submission.', 'INVALID_STATE_TRANSITION (reason_code submission_already_decided or matches_existing_hmo), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/submissions/{id}/resolve' => ['NOT_FOUND: no such submission or organization.', 'INVALID_STATE_TRANSITION (reason_code submission_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/submissions/{id}/reject' => ['NOT_FOUND: no such submission.', 'INVALID_STATE_TRANSITION (reason_code submission_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/submissions/{id}/request-info' => ['NOT_FOUND: no such submission.', 'INVALID_STATE_TRANSITION (reason_code submission_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmos/duplicates/{id}/classify' => ['NOT_FOUND: no such pair.', 'INVALID_STATE_TRANSITION (reason_code duplicate_already_reviewed), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'GET admin/hmos/imports/{id}' => ['NOT_FOUND: no such import.'],
        'GET admin/hmos/imports/{id}/records' => ['NOT_FOUND: no such import.'],
        'POST admin/hmos/imports/{id}/abandon' => ['NOT_FOUND: no such import.', 'INVALID_STATE_TRANSITION (reason_code import_closed), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'GET doctors/{doctorId}/accepted-hmos' => ['NOT_FOUND: no active doctor with this id.'],
        'GET doctors/{doctorId}/accepted-hmos/records' => ['NOT_FOUND: no such doctor.'],
        'POST doctors/{doctorId}/accepted-hmos' => ['NOT_FOUND: no such doctor or organization.', 'INVALID_STATE_TRANSITION (reason_code doctor_not_verified, acceptance_exists, open_acceptance_limit or hmo_merged), DAILY_LIMIT_REACHED (reason_code daily_acceptance_limit), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'DELETE doctors/{doctorId}/accepted-hmos/{id}' => ['NOT_FOUND: no such doctor or acceptance.', 'INVALID_STATE_TRANSITION (reason_code acceptance_closed), or CONCURRENT_MODIFICATION (retry).'],
        'GET clinics/{clinicId}/accredited-hmos' => ['NOT_FOUND: no active clinic with this id.'],
        'GET clinics/{clinicId}/locations/{locationId}/hmo-accreditations' => ['NOT_FOUND: no such location of this clinic.'],
        'POST clinics/{clinicId}/locations/{locationId}/hmo-accreditations' => ['NOT_FOUND: no such location of this clinic, or no such organization.', 'INVALID_STATE_TRANSITION (reason_code accreditation_exists: one is waiting for review, or is on record from that date; open_accreditation_limit; hmo_merged), DAILY_LIMIT_REACHED (reason_code daily_accreditation_limit), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'DELETE clinics/{clinicId}/locations/{locationId}/hmo-accreditations/{id}' => ['NOT_FOUND: no such accreditation of this location.', 'INVALID_STATE_TRANSITION (reason_code accreditation_closed), or CONCURRENT_MODIFICATION (retry).'],
        'POST clinics/{clinicId}/locations/{locationId}/hmo-accreditations/{id}/documents' => ['NOT_FOUND: no such accreditation of this location.', 'INVALID_STATE_TRANSITION (reason_code accreditation_closed or document_limit), or CONCURRENT_MODIFICATION (retry).'],
        'GET admin/hmo-reviews/accreditations/{id}' => ['NOT_FOUND: no such accreditation.'],
        'GET admin/hmo-reviews/accreditations/{id}/documents/{documentId}/file' => ['NOT_FOUND: no such document.', 'INVALID_STATE_TRANSITION (reason_code document_not_available: it has not passed the malware scan).'],
        'POST admin/hmo-reviews/acceptances/{id}/verify' => ['NOT_FOUND: no such acceptance.', 'INVALID_STATE_TRANSITION (reason_code acceptance_already_decided or hmo_merged), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmo-reviews/accreditations/{id}/verify' => ['NOT_FOUND: no such accreditation.', 'INVALID_STATE_TRANSITION (reason_code accreditation_already_decided, documents_required or hmo_merged), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmo-reviews/acceptances/{id}/reject' => ['NOT_FOUND: no such acceptance.', 'INVALID_STATE_TRANSITION (reason_code acceptance_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
        'POST admin/hmo-reviews/accreditations/{id}/reject' => ['NOT_FOUND: no such accreditation.', 'INVALID_STATE_TRANSITION (reason_code accreditation_already_decided), or CONCURRENT_MODIFICATION (retry with the same key).'],
    ];

    /** Operations with no request body or query to validate: Scramble would add a 422 that can never happen. */
    private const WALK_IN_NO_422 = ['POST walk-ins/{id}/arrive', 'POST walk-ins/queues/{id}/pause', 'POST walk-ins/queues/{id}/open', 'GET walk-ins/{id}',
        'POST walk-ins/{id}/recall', 'POST walk-ins/{id}/skip', 'POST walk-ins/{id}/no-show', 'POST walk-ins/{id}/return'];

    public function __invoke(OpenApi $openApi): void
    {
        $envelope = $this->envelope();
        $openApi->components->addSchema('ErrorEnvelope', Schema::fromType($envelope));
        $ref = new Reference('schemas', 'ErrorEnvelope', $openApi->components);

        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $method => $operation) {
                if (in_array(strtoupper((string) $method).' '.ltrim($path->path, '/'), self::PUSH_PREFERENCE_403, true)) {
                    $operation->addResponse(Response::make(403)->setContent('application/json', $ref)->setDescription('FORBIDDEN: the account has a privileged role and has not completed multi-factor sign-in (mfa.satisfied). Set up MFA, then sign in again.'));
                }
                $description = self::WALK_IN_409[strtoupper((string) $method).' '.ltrim($path->path, '/')] ?? self::CONSULTATION_409[strtoupper((string) $method).' '.ltrim($path->path, '/')] ?? null;
                if ($description !== null) {
                    $operation->addResponse(Response::make(409)->setContent('application/json', $ref)->setDescription($description));
                }
                $this->documentWalkInOperation($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                $this->documentAppointmentOperation($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                $this->documentPaymentOperation($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                $this->documentPayoutOperation($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                $this->documentHmoExtras($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                $this->documentIdempotency($operation, strtoupper((string) $method), ltrim($path->path, '/'), $ref);
                $this->documentHmoPermission($operation, strtoupper((string) $method), ltrim($path->path, '/'), $ref);
                $this->documentBookingPolicies($operation, strtoupper((string) $method).' '.ltrim($path->path, '/'), $ref);
                foreach (self::HMO_REFUSALS[strtoupper((string) $method).' '.ltrim($path->path, '/')] ?? [] as $i => $text) {
                    $operation->addResponse(Response::make([404, 409][$i])->setContent('application/json', $ref)->setDescription($text));
                }
            }
            if (! str_contains($path->path, 'presence/')) {
                continue;
            }
            foreach ($path->operations as $method => $operation) {
                $isCheckIn = str_ends_with($path->path, 'presence/check-in');
                if (strtolower((string) $method) === 'get') {
                    if (str_contains($path->path, 'presence/doctors/')) {
                        $operation->addResponse(Response::make(404)->setDescription('No active, listed doctor with this id.')->setContent('application/json', $ref));
                    }

                    continue;
                }

                $isCheckOut = str_ends_with($path->path, 'presence/check-out');
                $activeNote = str_ends_with($path->path, 'presence/unavailable') ? ' ACTIVE_CONSULTATION: a consultation is in progress; end it first (errors carry no ids).' : '';
                if (str_ends_with($path->path, 'presence/break/start')) {
                    $activeNote = ' ACTIVE_CONSULTATION (reason_code `in_progress` or `called`): a consultation is in progress, or a walk-in patient is called to this doctor; end it, or start, skip or mark that patient no-show first (no ids).';
                }
                if ($isCheckOut) {
                    $activeNote = ' ACTIVE_CONSULTATION (reason_code `in_progress`, `interrupted` or `called`): a consultation is in progress or interrupted, or a walk-in patient is called; end it, or start, skip or mark that patient no-show first (no ids).';
                }
                $baseNote = $isCheckIn ? 'INVALID_STATE_TRANSITION, reason_code `open_session`: the doctor already has an open session in another state or at another location (errors.clinic_location_id only for the doctor and staff of that location), or `change_in_progress` (CONCURRENT_MODIFICATION): retry.'
                    : ($isCheckOut ? 'INVALID_STATE_TRANSITION, reason_code `not_checked_in`: no open session at this location (a retry after a success lands here: refetch GET /presence/me), or `change_in_progress` (CONCURRENT_MODIFICATION): retry.'
                    : 'INVALID_STATE_TRANSITION: the move is not allowed from the current status (reason_code `not_checked_in` or `invalid_transition`; errors.status is the current status), or `change_in_progress` (CONCURRENT_MODIFICATION): retry. A repeat of the state already reached is a 200, not a 409.');
                $operation->addResponse(Response::make(409)->setContent('application/json', $ref)->setDescription(trim($activeNote.' '.$baseNote)));

                if ($isCheckIn) {
                    $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Reference && $r->fullName === 'ValidationException')));
                    $operation->addResponse(Response::make(422)->setContent('application/json', $ref)->setDescription('VALIDATION_FAILED. For a check-in the rules refused, reason_code is one of: '.self::CHECK_IN_REASONS.'; otherwise errors lists the invalid fields.'));
                }
            }
        }

        $this->documentAccountCheck($openApi, $ref);
    }

    /** A clinic's booking settings: standing is checked in the module (BookingPolicyAccess), so the 403 and 404 are declared here. */
    private function documentBookingPolicies(Operation $operation, string $key, Reference $ref): void
    {
        if (! str_contains($key, 'clinics/{clinicId}/booking-policies')) {
            return;
        }
        $documented = collect($operation->responses ?? [])->map(fn ($r) => $r instanceof Response ? (int) $r->code : null)->all();
        foreach ([403 => 'FORBIDDEN: a member of the clinic without clinics.manage_booking_policy, or (writing) a location outside the membership.',
            404 => 'NOT_FOUND: no active membership of this clinic, or the location or service mode is not an active one of this clinic.'] as $code => $text) {
            if (! in_array($code, $documented, true)) {
                $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($text));
            }
        }
    }

    /** Every signed-in operation can answer 409 ACCOUNT_CHANGED (the X-Account-Id check); it joins the operation's own 409 text. */
    private function documentAccountCheck(OpenApi $openApi, Reference $ref): void
    {
        $text = 'ACCOUNT_CHANGED: X-Account-Id names another account than the signed-in one; nothing was read or written.';
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                if (($operation->security ?? []) === []) {
                    continue;
                }
                $own = null;
                foreach ($operation->responses ?? [] as $response) {
                    if ($response instanceof Response && (int) $response->code === 409) {
                        $own = $response;
                    }
                }
                if ($own !== null) {
                    $own->setDescription(rtrim($own->description).' '.$text);
                } else {
                    $operation->addResponse(Response::make(409)->setContent('application/json', $ref)->setDescription($text));
                }
            }
        }
    }

    /** Answers beyond 403, 404 and 409 that the HMO rules add to an operation. */
    private function documentHmoExtras(Operation $operation, string $key, Reference $ref): void
    {
        $add = function (int $code, string $description) use ($operation, $ref): void {
            $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Response && (int) $r->code === $code)
                && ! ($code === 422 && $r instanceof Reference && str_contains((string) $r->fullName, 'ValidationException'))));
            $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($description));
        };
        if ($key === 'POST admin/hmos/imports') {
            $add(503, 'DEPENDENCY_UNAVAILABLE (reason_code scanner_unavailable): the file could not be scanned for malware. Retry later.');
        }
        if ($key === 'POST walk-ins') {
            $add(422, 'VALIDATION_FAILED: errors lists the invalid fields. For a saved HMO card the rules refused, reason_code is one of membership_not_found, membership_retired, membership_pending_organization, membership_not_valid_on_date, hmo_not_accepted, clinic_not_accredited or hmo_not_on_register.');
        }
        if ($key === 'POST admin/hmos/{id}/merge') {
            $add(422, 'VALIDATION_FAILED: errors lists the invalid fields; reason_code same_hmo, destination_not_found, destination_not_active, destination_not_verified or destination_not_on_register (a listed organization is never merged into an unlisted one).');
        }
    }

    /** A route behind `hmo.permission` answers 403; so does a clinic location or a review the caller has no right to. */
    private function documentHmoPermission(Operation $operation, string $method, string $path, Reference $ref): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === "api/v1/{$path}" && in_array($method, $route->methods(), true));
        $guarded = $route !== null && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'hmo.permission:'));
        $documented = collect($operation->responses ?? [])->contains(fn ($r) => $r instanceof Response ? (int) $r->code === 403 : str_contains((string) $r->fullName, 'AuthorizationException'));
        if ($guarded && ! $documented) {
            $reviewed = str_contains($path, 'hmo-reviews/') && $method === 'POST' ? ' reason_code conflict_of_interest: you submitted it, or it concerns you or your clinic.' : '';
            $operation->addResponse(Response::make(403)->setContent('application/json', $ref)->setDescription('FORBIDDEN: the caller lacks the permission, or has no authority over this record.'.$reviewed));
        }
    }

    /**
     * Every route behind `idempotent` lists the header, read from the route itself so the document cannot drift. Runs after the module
     * documenters, so an operation they already described is left as it is.
     */
    private function documentIdempotency(Operation $operation, string $method, string $path, Reference $ref): void
    {
        $listed = collect($operation->parameters)->contains(fn ($p) => $p instanceof Parameter && $p->name === 'Idempotency-Key');
        $idempotent = ! $listed && collect(Route::getRoutes()->getRoutes())->contains(
            fn ($route) => $route->uri() === "api/v1/{$path}" && in_array($method, $route->methods(), true) && in_array('idempotent', $route->gatherMiddleware(), true));
        if (! $idempotent) {
            return;
        }
        $operation->addResponse(Response::make(400)->setContent('application/json', $ref)->setDescription('BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing. Reuse a key only to retry the same request; any 4xx answer is replayed for 48 hours.'));
        $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
        $parameter->required = true;
        $operation->addParameters([$parameter]);
        if (str_contains($path, 'mfa-reset') || (str_contains($path, 'role-grant-requests') && $method === 'POST')) {
            $operation->addResponse(Response::make(404)->setContent('application/json', $ref)->setDescription('NOT_FOUND: no such account or request.'));
        }
    }

    /** The PUSH switch routes: mfa.satisfied can refuse a privileged user with 403 (HAG-38). */
    private const PUSH_PREFERENCE_403 = ['GET notifications/preferences', 'PUT notifications/preferences'];

    /** @param  Reference  $ref  the ErrorEnvelope schema */
    private function documentWalkInOperation(Operation $operation, string $key, Reference $ref): void
    {
        $has = fn (int $code) => collect($operation->responses ?? [])->contains(fn ($r) => $r instanceof Response && (int) $r->code === $code);
        $add = function (int $code, string $description) use ($operation, $ref, $has): void {
            if (! $has($code)) {
                $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($description));
            }
        };

        if (in_array($key, self::CONSULTATION_WRITES, true)) {
            $add(404, 'NOT_FOUND: no such consultation, or the caller has no standing at it (its existence is not revealed). For complete: no consultation exists for this entry.');
            $add(403, 'FORBIDDEN: the caller can see the consultation but may not start or end it (only its own doctor may).');
        }
        if (in_array($key, self::WALK_IN_404, true)) {
            $add(404, 'NOT_FOUND: no such record, or the caller has no standing at it (its existence is not revealed).');
        }
        if ($key === 'GET consultations/{id}') {
            $add(404, 'NOT_FOUND: no such consultation, or the caller has no standing at it (its existence is not revealed).');
        }
        if (in_array($key, ['GET consultations', 'GET consultations/{id}'], true)) {
            $add(403, 'FORBIDDEN: the caller lacks consultations.view (FINANCE_OFFICER and SUPER_ADMIN have no standing here).');
        }
        if ($key === 'GET clinics/{clinicId}/doctor-assignments/{assignmentId}/walkin-policy') {
            $add(403, 'FORBIDDEN: clinics.update is needed at the assignment\'s location.');
        }
        if (in_array($key, self::WALK_IN_IDEMPOTENT, true) || in_array($key, self::CONSULTATION_WRITES, true)) {
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing. Reuse a key only to retry the same request; any 4xx answer is replayed for 48 hours.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if (in_array($key, self::WALK_IN_NO_422, true) || in_array($key, self::CONSULTATION_WRITES, true)) {
            $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Reference && str_contains((string) $r->fullName, 'ValidationException')) && ! ($r instanceof Response && (int) $r->code === 422)));
        }
    }

    private function documentAppointmentOperation(Operation $operation, string $key, Reference $ref): void
    {
        if (! str_starts_with(explode(' ', $key, 2)[1], 'appointments') || str_ends_with($key, '/payment')) {
            return;
        }
        $add = function (int $code, string $description) use ($operation, $ref): void {
            if (! collect($operation->responses ?? [])->contains(fn ($r) => $r instanceof Response && (int) $r->code === $code)) {
                $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($description));
            }
        };
        if (isset(self::APPOINTMENT_409[$key])) {
            $add(409, self::APPOINTMENT_409[$key]);
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing. Reuse a key only to retry the same request; any 4xx answer is replayed for 48 hours.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if ($key === 'POST appointments') {
            $add(404, 'NOT_FOUND: no such hold of yours.');
        } elseif (str_contains($key, '{id}')) {
            $add(404, 'NOT_FOUND: no such appointment, or the caller has no standing at it (its existence is not revealed).');
        }
        if (str_ends_with($key, '/check-in') || str_ends_with($key, '/no-show')) {
            // No body to validate: the 422 Scramble adds can never happen.
            $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Reference && str_contains((string) $r->fullName, 'ValidationException'))));
        }
        if ($key !== 'POST appointments') {
            $add(403, 'FORBIDDEN: the caller lacks the permission, or may see the appointment but not do this.');
        }
    }

    /** Payout refusals (Phase 6, doctor payouts), by operation. */
    private const PAYOUT_WRITES = [
        'POST admin/payouts' => ['409' => 'INVALID_STATE_TRANSITION (reason_code no_payout_account, payout_account_unverified: no second person has verified the account yet, or payout_account_recent), or CONCURRENT_MODIFICATION (retry with the same key).', '422' => 'VALIDATION_FAILED; errors.amount with reason_code below_minimum or exceeds_withdrawable (the amount is checked against the ledger under lock).'],
        'POST admin/payouts/{id}/approve' => ['409' => 'INVALID_STATE_TRANSITION (reason_code invalid_state: not waiting for approval; payout_account_changed: cancel it and make a new one; payout_account_unverified: the account is not verified), or CONCURRENT_MODIFICATION (retry).'],
        'POST admin/payouts/{id}/mark-paid' => ['409' => 'INVALID_STATE_TRANSITION (reason_code invalid_state: not approved; payout_account_changed; payout_account_unverified), or CONCURRENT_MODIFICATION (retry).', '422' => 'VALIDATION_FAILED; errors.bank_reference with reason_code reference_in_use when the reference is on another payout.'],
        'POST admin/payouts/{id}/cancel' => ['409' => 'INVALID_STATE_TRANSITION (reason_code invalid_state: already paid or cancelled), or CONCURRENT_MODIFICATION (retry).'],
        'PUT admin/doctors/{doctorProfileId}/payout-account' => ['409' => 'INVALID_STATE_TRANSITION (reason_code open_payout: an approved payout waits to be paid), or CONCURRENT_MODIFICATION (retry with the same key).', '422' => 'VALIDATION_FAILED; errors.account_number with reason_code account_in_use when the number is active for another doctor.'],
        'POST admin/doctors/{doctorProfileId}/payout-account/verify' => ['409' => 'INVALID_STATE_TRANSITION (reason_code no_payout_account; payout_account_changed: the account was changed since you read it, so read it again), or CONCURRENT_MODIFICATION (retry with the same key).', '422' => 'VALIDATION_FAILED (account_id, reason).'],
    ];

    private function documentPayoutOperation(Operation $operation, string $key, Reference $ref): void
    {
        $isRead = in_array($key, ['GET admin/payouts', 'GET admin/payouts/{id}', 'GET admin/doctors/{doctorProfileId}/payout-account'], true);
        if (! $isRead && ! isset(self::PAYOUT_WRITES[$key])) {
            return;
        }
        $add = function (int $code, string $description) use ($operation, $ref): void {
            $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Response && (int) $r->code === $code)));
            $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($description));
        };
        if ($isRead) {
            $add(403, $key === 'GET admin/payouts'
                ? 'FORBIDDEN: the caller lacks payouts.view, or holds it only at a scope with nothing to show (a clinic manager).'
                : 'FORBIDDEN: the caller lacks payouts.view'.($key === 'GET admin/payouts/{id}' ? '.' : ' at global scope (a doctor has no access to the account in this version).'));
            if ($key !== 'GET admin/payouts') {
                $add(404, $key === 'GET admin/payouts/{id}' ? 'NOT_FOUND: no such payout, or it belongs to another doctor (its existence is not revealed).' : 'NOT_FOUND: no such doctor.');
            }

            return;
        }
        $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
        $add(401, 'UNAUTHENTICATED, or STEP_UP_REQUIRED: a fresh step-up is needed.');
        $add(403, 'FORBIDDEN: the caller lacks payouts.process; or, maker-checker, created the payout they are approving, or set the account they are verifying; or is the doctor being paid, or works with the doctor at a clinic. IDEMPOTENCY_AUTHORITY_CHANGED: a replayed key, but your access changed; the first request may have succeeded, so read the current state.');
        if ($key !== 'POST admin/payouts') {
            $add(404, str_contains($key, 'admin/doctors/') ? 'NOT_FOUND: no such doctor.' : 'NOT_FOUND: no such payout.');
        } else {
            $add(404, 'NOT_FOUND: no such doctor.');
        }
        foreach (self::PAYOUT_WRITES[$key] as $code => $description) {
            $add((int) $code, $description);
        }
        $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
        $parameter->required = true;
        $operation->addParameters([$parameter]);
    }

    private function documentPaymentOperation(Operation $operation, string $key, Reference $ref): void
    {
        $add = function (int $code, string $description) use ($operation, $ref): void {
            $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($r) => ! ($r instanceof Response && (int) $r->code === $code)));
            $operation->addResponse(Response::make($code)->setContent('application/json', $ref)->setDescription($description));
        };
        if ($key === 'POST auth/otp/verify') {
            $add(429, 'RATE_LIMITED: too many attempts. Either the per-IP limit, or the destination is paused after too many wrong codes ("Too many attempts, try again later"; the same whether or not an account exists). Try again later; a new code will not help while paused.');
        }
        if ($key === 'POST availability/holds') {
            $add(409, 'SLOT_UNAVAILABLE: the time is taken, held or no longer offered. CONCURRENT_MODIFICATION: someone is working on this time (retry with the same key: it is released).');
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if ($key === 'POST admin/commission-rules') {
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $add(409, 'INVALID_STATE_TRANSITION (reason_code not_after_latest_rule, overlaps_rule or no_platform_rule), or CONCURRENT_MODIFICATION (retry with the same key: it is released).');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if (in_array($key, ['POST admin/refunds/{refundId}/approve', 'POST admin/refunds/{refundId}/reject'], true)) {
            $add(403, 'FORBIDDEN: the caller lacks refunds.approve, or made the cancellation, receives the money, or provides the appointment as its doctor or clinic (maker-checker). IDEMPOTENCY_AUTHORITY_CHANGED: a replayed key, but your access changed; the first request may have succeeded, so read the current state.');
            $add(404, 'NOT_FOUND: no such refund.');
            $add(409, 'INVALID_STATE_TRANSITION (reason_code already_decided, manual_only, payment_not_refundable or doctor_already_paid: the doctor may already be inside a payout, so Finance handles it by hand) or CONCURRENT_MODIFICATION (retry).');
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if (in_array($key, ['POST appointments/{id}/clinic-payment', 'POST admin/clinic-payments/{id}/void'], true)) {
            $record = str_starts_with($key, 'POST appointments/');
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $add(403, $record
                ? 'FORBIDDEN: the caller can see the visit but may not record payments at its location (no global role may), or (reason_code conflict_of_interest) is the patient or guardian, or made the booking.'
                : 'FORBIDDEN: the caller lacks payments.reconcile, or (reason_code conflict_of_interest) recorded it, belongs to that clinic or is part of the visit. STEP_UP is a 401.');
            $add(404, $record ? 'NOT_FOUND: no such appointment, or the caller has no standing at it.' : 'NOT_FOUND: no such clinic payment.');
            $add(409, ($record
                ? 'INVALID_STATE_TRANSITION (reason_code not_self_pay_at_clinic, consent_missing, visit_not_completed, nothing_to_pay or already_recorded)'
                : 'INVALID_STATE_TRANSITION (reason_code already_voided)').', or CONCURRENT_MODIFICATION (retry with the same key: it is released).');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if ($key === 'POST payments') {
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $add(403, 'FORBIDDEN: only the patient or an authorized guardian can pay.');
            $add(404, 'NOT_FOUND: no such appointment, or the caller has no standing at it.');
            $add(409, 'INVALID_STATE_TRANSITION (reason_code not_awaiting_payment, hold_expired, approval_time_passed, payment_in_progress or payment_under_review), or CONCURRENT_MODIFICATION (retry with the same key: it is released). A repeat of an old key replays its stored answer, also a payment that was cancelled since (its link is dead): use a new key for a new payment.');
            $add(503, 'DEPENDENCY_UNAVAILABLE: online payment is not available. Retry with the same key.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if ($key === 'POST payments/{id}/cancel') {
            $add(400, 'BAD_REQUEST: the Idempotency-Key header (a UUID or ULID) is missing.');
            $add(403, 'FORBIDDEN: the caller lacks appointments.create.');
            $add(404, 'NOT_FOUND: no such payment, or the caller is not its payer (the patient or a current guardian).');
            $add(409, 'INVALID_STATE_TRANSITION (reason_code payment_already_paid, payment_not_cancellable or payment_under_review), or CONCURRENT_MODIFICATION (retry with the same key: it is released). A refusal is stored for 48 hours and repeats for its key: try again with a new key.');
            $add(503, 'DEPENDENCY_UNAVAILABLE: online payment is not available. Retry with the same key.');
            $parameter = (new Parameter('Idempotency-Key', 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))->description('A new UUID or ULID for each distinct request; the same one when retrying it.');
            $parameter->required = true;
            $operation->addParameters([$parameter]);
        }
        if (in_array($key, ['GET payments/{id}', 'GET appointments/{id}/payment'], true)) {
            $add(403, $key === 'GET payments/{id}'
                ? 'FORBIDDEN: the caller lacks payments.view. Anyone but the payer gets 404.'
                : 'FORBIDDEN: the caller lacks payments.view, or may see the appointment but is not its payer.');
            $add(404, 'NOT_FOUND: no such payment or appointment for this caller, or no payment was started.');
        }
        if ($key === 'GET payments/latest') {
            $add(403, 'FORBIDDEN: the caller lacks payments.view.');
            $add(404, 'NOT_FOUND: no payment was ever started for the caller or their dependants.');
        }
        if ($key === 'POST payments/webhooks/{provider}') {
            $add(401, 'UNAUTHENTICATED: the signature is missing, wrong or too old.');
            $add(404, 'NOT_FOUND: unknown or disabled provider.');
        }
    }

    private function envelope(): ObjectType
    {
        $code = (new StringType)->enum(array_map(fn (ErrorCode $c) => $c->value, ErrorCode::cases()))->setDescription('Stable machine-readable error code.');

        $messages = new ArrayType;
        $messages->items = new StringType;

        return (new ObjectType)
            ->addProperty('success', (new BooleanType)->enum([false]))
            ->addProperty('message', (new StringType)->setDescription('Safe to show; never personal or clinical data.'))
            ->addProperty('errors', (new ObjectType)->additionalProperties($messages)->setDescription('Field name to a list of messages, or a state hint such as {"status": ["IN"]}.'))
            ->addProperty('code', $code)
            ->addProperty('reason_code', (new StringType)->enum(self::REASON_CODES)->setDescription('Optional finer reason inside the code, for example `no_assignment` or `open_session`. Absent when the code says it all.'))
            ->addProperty('request_id', (new StringType)->nullable(true))
            ->setRequired(['success', 'message', 'errors', 'code', 'request_id']);
    }
}
