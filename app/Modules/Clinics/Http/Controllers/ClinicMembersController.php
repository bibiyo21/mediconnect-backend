<?php

namespace App\Modules\Clinics\Http\Controllers;

use App\Modules\Audit\Contracts\RecordsAudit;
use App\Modules\Clinics\Http\Requests\AddMemberRequest;
use App\Modules\Clinics\Http\Resources\ClinicManagementResource;
use App\Modules\Clinics\Models\ClinicMember;
use App\Modules\Clinics\Services\ClinicGuard;
use App\Modules\Clinics\Services\MemberInvitations;
use App\Modules\Notifications\Contracts\TerminatesRealtimeSessions;
use App\Modules\Rbac\Contracts\AssignsRoles;
use App\Modules\Rbac\Enums\Role;
use App\Modules\Users\Models\User;
use App\Shared\Exceptions\InvalidValue;
use App\Shared\Http\ApiResponse;
use App\Shared\ValueObjects\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clinic staff (`clinics.manage_staff`, clinic-scoped). Membership is the
 * source of truth for clinic access (D-17). Adding is an invitation the person
 * accepts (MemberInvitations, HAG-125); the global role label (CLINIC_MANAGER
 * or CLINIC_STAFF) comes with the first membership and goes with the last.
 */
final class ClinicMembersController
{
    public function __construct(
        private readonly ClinicGuard $guard,
        private readonly MemberInvitations $invitations,
        private readonly AssignsRoles $roles,
        private readonly RecordsAudit $audit,
        private readonly TerminatesRealtimeSessions $realtime,
    ) {}

    public function store(AddMemberRequest $request, string $clinicId): JsonResponse
    {
        $locationId = $request->input('clinic_location_id');
        // A location row needs access at that location; a clinic-wide row needs clinic-wide access,
        // so a manager restricted to one location cannot widen anyone's reach (or their own).
        $clinic = is_string($locationId)
            ? $this->guard->authorizeAtLocation($request, 'clinics.manage_staff', $clinicId, $locationId)
            : $this->guard->authorizeWide($request, 'clinics.manage_staff', $clinicId);

        [$type, $address] = $this->typedAddress($request);
        /** @var User $actor */
        $actor = $request->user();
        if ($address === ($type === 'EMAIL' ? mb_strtolower((string) $actor->email) : $actor->mobile_e164)) {
            throw ValidationException::withMessages(['member' => ['You cannot change your own membership. Ask another manager.']]);
        }
        // Nothing is looked up by account here: the answer is the same whether or not one uses the address (HAG-125).
        $this->invitations->invite($clinic->id, is_string($locationId) ? $locationId : null, Role::from((string) $request->input('member_role')), $type, $address, $actor);

        return ApiResponse::success(new ClinicManagementResource(ClinicManagementController::loaded($clinic), $this->guard->abilities($request, $clinic->id), $this->guard->memberListLocations($request, $clinic->id)), status: 201);
    }

    public function destroy(Request $request, string $clinicId, string $memberId): JsonResponse
    {
        $clinic = $this->guard->authorize($request, 'clinics.manage_staff', $clinicId);
        /** @var ClinicMember $member */
        $member = ClinicMember::where('clinic_id', $clinic->id)->where('status', 'ACTIVE')->whereKey($memberId)->firstOrFail();
        /** @var User $actor */
        $actor = $request->user();

        // Same rule as adding: a location row needs access at that location, a clinic-wide row clinic-wide access.
        $member->clinic_location_id !== null
            ? $this->guard->authorizeAtLocation($request, 'clinics.manage_staff', $clinicId, $member->clinic_location_id)
            : $this->guard->authorizeWide($request, 'clinics.manage_staff', $clinicId);

        if ($member->user_id === $actor->id) {
            throw ValidationException::withMessages(['member' => ['You cannot change your own membership. Ask another manager.']]);
        }

        DB::transaction(function () use ($member, $clinic) {
            // Before anything else, as accepting does: an accept of this person elsewhere then happens wholly before or after this removal.
            $user = $this->invitations->lockedUser($member->user_id);
            // Read again: another removal may have committed while this one waited. One removal, one audit row.
            $member = ClinicMember::where('status', 'ACTIVE')->whereKey($member->id)->firstOrFail();
            $member->forceFill(['status' => 'REMOVED', 'removed_at' => now()])->save();
            $stillHolds = ClinicMember::where('user_id', $member->user_id)->where('member_role', $member->member_role)->where('status', 'ACTIVE')->exists();
            if (! $stillHolds) {
                $this->roles->revoke($user, Role::from($member->member_role));
            }
            $this->audit->record('clinic.member_removed', 'clinic_member', $member->id, ['user_id' => $member->user_id], clinicId: $clinic->id);
            // M-3: the clinic and queue channels they joined must not outlive the membership (after commit).
            // Any future change that narrows a membership's role or location must call this too.
            $this->realtime->terminateForUser($member->user_id, 'membership_removed');
        });

        return ApiResponse::success(new ClinicManagementResource(ClinicManagementController::loaded($clinic), $this->guard->abilities($request, $clinic->id), $this->guard->memberListLocations($request, $clinic->id)));
    }

    /** @return array{0: 'EMAIL'|'MOBILE', 1: string} the typed address, normalised */
    private function typedAddress(AddMemberRequest $request): array
    {
        $email = $request->input('email');
        if (is_string($email) && $email !== '') {
            return ['EMAIL', mb_strtolower(trim($email))];
        }
        try {
            return ['MOBILE', PhoneNumber::parse((string) $request->input('mobile'))->e164];
        } catch (InvalidValue $e) {
            throw ValidationException::withMessages(['mobile' => [$e->getMessage()]]);
        }
    }
}
