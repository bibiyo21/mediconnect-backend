<?php

namespace App\Modules\Accreditation\Http\Controllers;

use App\Modules\Accreditation\Http\Requests\StoreAccreditationRequest;
use App\Modules\Accreditation\Http\Requests\UploadAccreditationDocumentRequest;
use App\Modules\Accreditation\Http\Resources\AccreditationResource;
use App\Modules\Accreditation\Http\Resources\AccreditedHmoResource;
use App\Modules\Accreditation\Services\AccreditationDocuments;
use App\Modules\Accreditation\Services\ClinicAccreditations;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** A clinic's HMO accreditations (§12.9), per location (`hmos.manage_accreditation` at that location). */
final class ClinicAccreditationsController
{
    public function __construct(private readonly ClinicAccreditations $accreditations, private readonly AccreditationDocuments $documents) {}

    /** Public: verified, current accreditations only (D-29). */
    public function published(string $clinicId): JsonResponse
    {
        return ApiResponse::success(AccreditedHmoResource::collection($this->accreditations->published($clinicId)));
    }

    public function index(Request $request, string $clinicId, string $locationId): JsonResponse
    {
        $this->accreditations->authorize($this->user($request), $clinicId, $locationId);

        return ApiResponse::success(AccreditationResource::collection($this->accreditations->forLocation($locationId)));
    }

    /** Submit for verification, then upload its documents. Needs an `Idempotency-Key`. */
    public function store(StoreAccreditationRequest $request, string $clinicId, string $locationId): JsonResponse
    {
        $user = $this->user($request);
        $this->accreditations->authorize($user, $clinicId, $locationId);
        /** @var array{hmo_id: string, accreditation_reference?: string|null, effective_from: string, effective_until?: string|null} $data */
        $data = $request->validated();

        return ApiResponse::success(new AccreditationResource($this->accreditations->create($user, $locationId, $data)), message: 'The accreditation was submitted for verification.', status: 201);
    }

    public function destroy(Request $request, string $clinicId, string $locationId, string $id): JsonResponse
    {
        $user = $this->user($request);
        $this->accreditations->authorize($user, $clinicId, $locationId);
        $this->accreditations->end($user, $locationId, $id);

        return ApiResponse::success(null, message: 'The accreditation was ended.');
    }

    /** Add a document to a pending accreditation. It is scanned before anyone can read it. */
    public function upload(UploadAccreditationDocumentRequest $request, string $clinicId, string $locationId, string $id): JsonResponse
    {
        $user = $this->user($request);
        $this->accreditations->authorize($user, $clinicId, $locationId);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $this->documents->store($user, $locationId, $id, $file, (string) $request->validated('document_type'));

        return ApiResponse::success(new AccreditationResource($this->accreditations->find($id)), message: 'The document was uploaded.', status: 201);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
