<?php

namespace App\Modules\Clinics\Http\Controllers;

use App\Modules\Clinics\Contracts\ClinicAccess;
use App\Modules\Clinics\Http\Resources\ClinicMemberInvitationResource;
use App\Modules\Clinics\Models\ClinicMemberInvitation;
use App\Modules\Clinics\Services\ClinicGuard;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Waiting invitations as a clinic sees and withdraws them (`clinics.manage_staff`, clinic-scoped). */
final class ClinicMemberInvitationsController
{
    public function __construct(private readonly ClinicGuard $guard, private readonly ClinicAccess $access, private readonly MemberInvitations $invitations) {}

    public function index(Request $request, string $clinicId): JsonResponse
    {
        $clinic = $this->guard->authorize($request, 'clinics.manage_staff', $clinicId);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        /** @var User $user */
        $user = $request->user();

        // A location-restricted manager sees the invitations of their own locations: the ones they could have sent.
        $page = ClinicMemberInvitation::query()->where('clinic_id', $clinic->id)->waiting()
            ->when(! $this->access->allowsClinicWide($user, 'clinics.manage_staff', $clinic->id),
                fn ($q) => $q->whereIn('clinic_location_id', $this->access->allowedLocationIds($user, 'clinics.manage_staff', $clinic->id)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::success(ClinicMemberInvitationResource::collection($page->items()), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function destroy(Request $request, string $clinicId, string $invitationId): JsonResponse
    {
        $clinic = $this->guard->authorize($request, 'clinics.manage_staff', $clinicId);
        $invitation = ClinicMemberInvitation::where('clinic_id', $clinic->id)->whereKey($invitationId)->firstOrFail();
        // Same rule as removing a member: a location row needs access at that location, a clinic-wide row clinic-wide access.
        $invitation->clinic_location_id !== null
            ? $this->guard->authorizeAtLocation($request, 'clinics.manage_staff', $clinicId, $invitation->clinic_location_id)
            : $this->guard->authorizeWide($request, 'clinics.manage_staff', $clinicId);

        return ApiResponse::success(new ClinicMemberInvitationResource($this->invitations->withdraw($invitation)));
    }
}
