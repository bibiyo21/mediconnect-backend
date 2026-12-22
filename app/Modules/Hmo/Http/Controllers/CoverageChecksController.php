<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\DecideCoverageCheckRequest;
use App\Modules\Hmo\Http\Requests\ListCoverageChecksRequest;
use App\Modules\Hmo\Http\Requests\SelfPayConsentRequest;
use App\Modules\Hmo\Http\Resources\CoverageCheckResource;
use App\Modules\Hmo\Services\CoverageDecisions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** HMO coverage checks (§12.10, §15, increment 7B-1). Coverage is confirmed by the clinic by hand; there is no provider integration. */
final class CoverageChecksController
{
    public function __construct(private readonly CoverageDecisions $decisions) {}

    /** List the coverage checks of a clinic location. Needs `hmos.verify_coverage` at that location. Oldest first. */
    public function index(ListCoverageChecksRequest $request): JsonResponse
    {
        $page = $this->decisions->forLocation($this->user($request), (string) $request->validated('clinic_location_id'),
            $request->validated('status'), (int) $request->validated('page', 1));

        return ApiResponse::success(CoverageCheckResource::collection($page->items()), ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]);
    }

    /**
     * Record the answer of a coverage check.
     *
     * Needs an `Idempotency-Key`. VERIFIED confirms a PENDING_CONFIRMATION appointment. REJECTED and UNAVAILABLE charge nothing: the patient
     * is told and may consent to pay. `409` with a reason_code when it was already answered, the visit no longer waits, or the card was
     * removed; `403 conflict_of_interest` for your own or your dependant's coverage.
     */
    public function update(DecideCoverageCheckRequest $request, string $id): JsonResponse
    {
        /** @var array{status: string, loa_reference?: string|null, notes?: string|null} $data */
        $data = $request->validated();

        return ApiResponse::success(new CoverageCheckResource($this->decisions->decide($this->user($request), $id, $data)));
    }

    /**
     * Consent to pay yourself after coverage failed.
     *
     * Needs an `Idempotency-Key`. Only for your own or your dependant's appointment whose check is REJECTED or UNAVAILABLE and still held.
     * The appointment becomes a self-pay PENDING_PAYMENT one (CONFIRMED if the fee is zero) with a new payment hold; nothing is charged
     * until you pay it with POST /payments. `409 fee_changed` when the accepted fee is not the booked one.
     */
    public function selfPayConsent(SelfPayConsentRequest $request, string $id): JsonResponse
    {
        $appointmentId = $this->decisions->consentToSelfPay($this->user($request), $id, (int) $request->validated('accepted_fee_amount'));

        return ApiResponse::success(['appointment_id' => $appointmentId]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
