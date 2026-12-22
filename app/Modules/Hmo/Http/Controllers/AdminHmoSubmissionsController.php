<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\ApproveHmoSubmissionRequest;
use App\Modules\Hmo\Http\Requests\ListHmoPageRequest;
use App\Modules\Hmo\Http\Requests\NoteHmoSubmissionRequest;
use App\Modules\Hmo\Http\Requests\ResolveHmoSubmissionRequest;
use App\Modules\Hmo\Http\Resources\AdminHmoResource;
use App\Modules\Hmo\Http\Resources\AdminHmoSubmissionResource;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The review queue for patient HMO submissions (`hmos.verify`). Decisions are made under a row lock; a decided submission answers 409 `submission_already_decided`. */
final class AdminHmoSubmissionsController
{
    public function __construct(private readonly HmoSubmissions $submissions) {}

    /** The queue, oldest first. Default: the open ones (PENDING_REVIEW and NEEDS_INFO). Each has suggested organizations. */
    public function index(ListHmoPageRequest $request): JsonResponse
    {
        $page = $this->submissions->listAll($request->validated('status'), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(AdminHmoSubmissionResource::collection($page->items()), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /** Create and verify the organization the submission asked for. Refused with 409 `matches_existing_hmo` when the name already matches one. Memberships saved under the submission move to it. */
    public function approve(ApproveHmoSubmissionRequest $request, string $id): JsonResponse
    {
        $out = $this->submissions->approve($this->user($request), $id, $request->verifiedOrganization(), $request->validated('note'));

        return ApiResponse::success(['hmo' => new AdminHmoResource($out['hmo']), 'memberships_moved' => $out['memberships_moved'], 'memberships_skipped' => $out['memberships_skipped']], message: 'The submission was approved.');
    }

    /** Point the submission at an existing verified organization; memberships saved under it move there. */
    public function resolve(ResolveHmoSubmissionRequest $request, string $id): JsonResponse
    {
        $out = $this->submissions->resolve($this->user($request), $id, (string) $request->validated('hmo_id'), $request->validated('note'));

        return ApiResponse::success(['hmo' => new AdminHmoResource($out['hmo']), 'memberships_moved' => $out['memberships_moved'], 'memberships_skipped' => $out['memberships_skipped']], message: 'The submission was resolved.');
    }

    public function reject(NoteHmoSubmissionRequest $request, string $id): JsonResponse
    {
        $this->submissions->reject($this->user($request), $id, (string) $request->validated('note'));

        return ApiResponse::success(message: 'The submission was rejected.');
    }

    public function requestInfo(NoteHmoSubmissionRequest $request, string $id): JsonResponse
    {
        $this->submissions->requestInfo($this->user($request), $id, (string) $request->validated('note'));

        return ApiResponse::success(message: 'More information was requested.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
