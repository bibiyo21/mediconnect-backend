<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\ListMembershipsRequest;
use App\Modules\Hmo\Http\Requests\StoreMembershipRequest;
use App\Modules\Hmo\Http\Requests\UpdateMembershipRequest;
use App\Modules\Hmo\Http\Resources\MembershipResource;
use App\Modules\Hmo\Services\HmoMemberships;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Your own and your authorized dependents' HMO cards (`hmos.submit`). Anyone else's is 404. */
final class MembershipsController
{
    public function __construct(private readonly HmoMemberships $memberships) {}

    /** List saved cards, newest first. Removed cards are not listed. */
    public function index(ListMembershipsRequest $request): JsonResponse
    {
        $page = $this->memberships->list($this->user($request), $request->validated('patient_profile_id'), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(MembershipResource::collection($page->items()), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /**
     * Save a card. Needs an `Idempotency-Key`. 409 `membership_exists`, `membership_limit`, `hmo_merged`, `submission_already_decided`;
     * 422 `hmo_not_verified`, `plan_not_found`.
     */
    public function store(StoreMembershipRequest $request): JsonResponse
    {
        /** @var array{patient_profile_id: string, hmo_id?: string|null, hmo_submission_id?: string|null, hmo_plan_id?: string|null, membership_number: string, member_name: string, principal_member_id?: string|null, relationship_to_principal?: string|null, valid_from?: string|null, valid_until?: string|null} $data */
        $data = $request->validated();

        return ApiResponse::success(new MembershipResource($this->memberships->create($this->user($request), $data)), message: 'The card was saved.', status: 201);
    }

    /** Correct a card. Any change returns it to UNVERIFIED. */
    public function update(UpdateMembershipRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new MembershipResource($this->memberships->update($this->user($request), $id, $request->validated())), message: 'The card was updated.');
    }

    /** Remove a card. It is retired, not deleted: past bookings keep their reference. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->memberships->retire($this->user($request), $id);

        return ApiResponse::success(null, message: 'The card was removed.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
