<?php

namespace App\Modules\Rbac\Http\Controllers;

use App\Modules\Rbac\Enums\Role;
use App\Modules\Rbac\Http\Requests\ApproveRoleGrantRequest;
use App\Modules\Rbac\Http\Requests\CloseRoleGrantRequest;
use App\Modules\Rbac\Http\Requests\CreateRoleGrantRequest;
use App\Modules\Rbac\Http\Requests\ListRoleGrantRequestsRequest;
use App\Modules\Rbac\Http\Resources\RoleGrantRequestResource;
use App\Modules\Rbac\Services\RoleGrantReader;
use App\Modules\Rbac\Services\RoleGrantRequests;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Two-person grant of FINANCE_OFFICER (HAG-87). One SUPER_ADMIN asks, a different SUPER_ADMIN approves within 72 hours, and only then does the
 * account get the role. Every call needs an active SUPER_ADMIN; each change also needs a fresh MFA step-up and an `Idempotency-Key`.
 * Revoking FINANCE_OFFICER is not here: it stays one step in `PUT /admin/users/{id}/roles`.
 */
final class RoleGrantRequestsController
{
    public function __construct(private readonly RoleGrantRequests $requests, private readonly RoleGrantReader $reader) {}

    /** List requests, newest first. A pending request past its 72 hours is listed as EXPIRED. */
    public function index(ListRoleGrantRequestsRequest $request): JsonResponse
    {
        $page = $this->reader->list($request->validated('status'), (int) ($request->validated('per_page') ?? 25));

        return ApiResponse::success(RoleGrantRequestResource::collection($page->items()), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    /** One request. */
    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(new RoleGrantRequestResource($this->reader->find($id)));
    }

    /**
     * Ask for a role to be granted.
     *
     * Creates a PENDING request that expires after 72 hours. The role is not granted. Every other SUPER_ADMIN gets a generic notice. You cannot
     * ask for your own account; a second open request for the same account and role is refused with 409 `request_already_pending`.
     */
    public function store(CreateRoleGrantRequest $request): JsonResponse
    {
        $created = $this->requests->request($this->user($request), (string) $request->validated('user_id'), Role::from((string) $request->validated('role')), (string) $request->validated('reason'));

        return ApiResponse::success(new RoleGrantRequestResource($this->reader->find($created->id)), message: 'The request was made. A different SUPER_ADMIN must approve it within 72 hours.', status: 201);
    }

    /**
     * Approve a request and grant the role.
     *
     * Must be a different SUPER_ADMIN from the requester (and not the grantee): otherwise 403. An expired request answers 409 `request_expired`.
     * The grantee gets a generic notice.
     */
    public function approve(ApproveRoleGrantRequest $request, string $id): JsonResponse
    {
        $this->requests->approve($id, $this->user($request), $request->validated('reason'));

        return ApiResponse::success(new RoleGrantRequestResource($this->reader->find($id)), message: 'The role was granted.');
    }

    /** Reject a request, with a reason. A different SUPER_ADMIN from the requester; the requester cancels instead. */
    public function reject(CloseRoleGrantRequest $request, string $id): JsonResponse
    {
        $this->requests->reject($id, $this->user($request), (string) $request->validated('reason'));

        return ApiResponse::success(new RoleGrantRequestResource($this->reader->find($id)), message: 'The request was rejected.');
    }

    /** Withdraw your own request, with a reason. */
    public function cancel(CloseRoleGrantRequest $request, string $id): JsonResponse
    {
        $this->requests->cancel($id, $this->user($request), (string) $request->validated('reason'));

        return ApiResponse::success(new RoleGrantRequestResource($this->reader->find($id)), message: 'The request was cancelled.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
