<?php

namespace App\Modules\Accreditation\Http\Controllers;

use App\Modules\Accreditation\Http\Requests\StoreAcceptanceRequest;
use App\Modules\Accreditation\Http\Resources\AcceptanceResource;
use App\Modules\Accreditation\Http\Resources\PublicAcceptedHmoResource;
use App\Modules\Accreditation\Services\DoctorAcceptances;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The HMOs a doctor accepts (§12.8). */
final class AcceptedHmosController
{
    public function __construct(private readonly DoctorAcceptances $acceptances) {}

    /** Public: verified, current acceptance only, per location (D-29). */
    public function index(string $doctorId): JsonResponse
    {
        return ApiResponse::success(PublicAcceptedHmoResource::collection($this->acceptances->published($doctorId)));
    }

    /** All rows with `verification_status`: the doctor sees theirs, a clinic manager those of their locations (`hmos.manage_accreditation`). */
    public function records(Request $request, string $doctorId): JsonResponse
    {
        return ApiResponse::success(AcceptanceResource::collection($this->acceptances->records($this->user($request), $doctorId)));
    }

    /** Submit an acceptance for verification. It is not public until verified. Needs an `Idempotency-Key`. */
    public function store(StoreAcceptanceRequest $request, string $doctorId): JsonResponse
    {
        /** @var array{hmo_id: string, hmo_plan_id?: string|null, clinic_location_id?: string|null, consultation_type: string, effective_from: string, effective_until?: string|null, loa_required?: bool|null} $data */
        $data = $request->validated();

        return ApiResponse::success(new AcceptanceResource($this->acceptances->create($this->user($request), $doctorId, $data)), message: 'The acceptance was submitted for verification.', status: 201);
    }

    /** Stop accepting. The row is kept as EXPIRED. */
    public function destroy(Request $request, string $doctorId, string $id): JsonResponse
    {
        $this->acceptances->end($this->user($request), $doctorId, $id);

        return ApiResponse::success(null, message: 'The acceptance was ended.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
