<?php

namespace App\Modules\Accreditation\Http\Controllers;

use App\Modules\Accreditation\Http\Requests\ListReviewsRequest;
use App\Modules\Accreditation\Http\Requests\RejectRequest;
use App\Modules\Accreditation\Http\Requests\VerifyRequest;
use App\Modules\Accreditation\Http\Resources\AcceptanceResource;
use App\Modules\Accreditation\Http\Resources\AccreditationResource;
use App\Modules\Accreditation\Services\AccreditationDocuments;
use App\Modules\Accreditation\Services\ClinicAccreditations;
use App\Modules\Accreditation\Services\DoctorAcceptances;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Response as ResponseFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Verification of acceptance and accreditation (`hmos.verify`). Never by the person who submitted it or somebody it concerns. */
final class AdminAccreditationReviewController
{
    public function __construct(
        private readonly DoctorAcceptances $doctors,
        private readonly ClinicAccreditations $clinics,
        private readonly AccreditationDocuments $documents,
    ) {}

    /** Acceptance waiting for review (or `status`). */
    public function acceptances(ListReviewsRequest $request): JsonResponse
    {
        $page = $this->doctors->queue($request->validated('status'), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(AcceptanceResource::collection($page->items()), meta: $this->meta($page));
    }

    /** Accreditations waiting for review (or `status`). */
    public function accreditations(ListReviewsRequest $request): JsonResponse
    {
        $page = $this->clinics->queue($request->validated('status'), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(AccreditationResource::collection($page->items()), meta: $this->meta($page));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(new AccreditationResource($this->clinics->show($id)));
    }

    /** Download a clean document. Audited. */
    public function file(string $id, string $documentId): StreamedResponse
    {
        $file = $this->documents->read($id, $documentId);

        return ResponseFactory::streamDownload(function () use ($file): void {
            echo $file['contents'];
        }, $file['name'], ['Content-Type' => $file['mime'], 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    /** 403 `conflict_of_interest`, 409 `acceptance_already_decided`. Needs an `Idempotency-Key`. */
    public function verifyAcceptance(VerifyRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new AcceptanceResource($this->doctors->decide($this->user($request), $id, true, $request->validated('note'))), message: 'The acceptance was verified.');
    }

    /** Also withdraws a verified one. */
    public function rejectAcceptance(RejectRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new AcceptanceResource($this->doctors->decide($this->user($request), $id, false, (string) $request->validated('note'))), message: 'The acceptance was rejected.');
    }

    /** 409 `documents_required` without a clean document. */
    public function verifyAccreditation(VerifyRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new AccreditationResource($this->clinics->decide($this->user($request), $id, 'VERIFIED', $request->validated('note'))), message: 'The accreditation was verified.');
    }

    public function rejectAccreditation(RejectRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new AccreditationResource($this->clinics->decide($this->user($request), $id, 'REJECTED', (string) $request->validated('note'))), message: 'The accreditation was rejected.');
    }

    /**
     * @param  LengthAwarePaginator<int, \stdClass>  $page
     * @return array<string, int>
     */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
