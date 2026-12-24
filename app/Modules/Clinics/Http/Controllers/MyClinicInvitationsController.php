<?php

namespace App\Modules\Clinics\Http\Controllers;

use App\Modules\Clinics\Http\Resources\MyClinicInvitationResource;
use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in person's own clinic invitations, found by their verified email and mobile. */
final class MyClinicInvitationsController
{
    public function __construct(private readonly MemberInvitations $invitations) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = ClinicMemberInvitation::with(['clinic', 'location'])
            ->whereIn('contact_hash', MemberInvitations::hashesOf($this->user($request)))
            ->where('status', 'PENDING')->where('expires_at', '>', now())
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success(MyClinicInvitationResource::collection($page->items()), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function accept(Request $request, string $invitationId): JsonResponse
    {
        $invitation = $this->invitations->accept($this->own($request, $invitationId)->id, $this->user($request));

        return ApiResponse::success(new MyClinicInvitationResource($invitation->load(['clinic', 'location'])));
    }

    public function decline(Request $request, string $invitationId): JsonResponse
    {
        $invitation = $this->invitations->decline($this->own($request, $invitationId)->id, $this->user($request));

        return ApiResponse::success(new MyClinicInvitationResource($invitation->load(['clinic', 'location'])));
    }

    /** 404 for an invitation addressed to someone else. */
    private function own(Request $request, string $invitationId): ClinicMemberInvitation
    {
        return ClinicMemberInvitation::whereIn('contact_hash', MemberInvitations::hashesOf($this->user($request)))->whereKey($invitationId)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
