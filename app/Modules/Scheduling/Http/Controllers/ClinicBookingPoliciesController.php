<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Appointments\Contracts\BookingTermsQuote;
use App\Modules\Scheduling\Contracts\BookableSlots;
use App\Modules\Scheduling\Http\Requests\BookingPolicyExampleRequest;
use App\Modules\Scheduling\Http\Requests\UpdateBookingPolicyRequest;
use App\Modules\Scheduling\Http\Resources\BookingPolicyExampleResource;
use App\Modules\Scheduling\Http\Resources\BookingPolicyResource;
use App\Modules\Scheduling\Http\Resources\BookingPolicyVersionResource;
use App\Modules\Scheduling\Services\BookingPolicies;
use App\Modules\Scheduling\Services\BookingPolicyAccess;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A clinic's booking, reservation fee, follow-up and cancellation settings (booking-fees-design.md section 8). The clinic's manager only.
 * Saved settings are not applied to bookings yet.
 */
final class ClinicBookingPoliciesController
{
    public function __construct(private readonly BookingPolicies $policies, private readonly BookingPolicyAccess $access) {}

    /**
     * The booking settings in force.
     *
     * Every location the caller manages (version 0 when never set), then every service mode that has settings of its own. A change set to
     * start later is in `planned`, beside the settings in force now.
     */
    public function index(Request $request, string $clinicId): JsonResponse
    {
        $locations = $this->access->locations($this->user($request), $clinicId);

        return ApiResponse::success(BookingPolicyResource::collection($this->policies->current($locations)));
    }

    /**
     * Save the booking settings of a location or service mode.
     *
     * Adds a new version; earlier ones are kept and existing bookings are not changed. Needs an `Idempotency-Key`. 409
     * `CONCURRENT_MODIFICATION` when `expected_version` is not the current version.
     */
    public function update(UpdateBookingPolicyRequest $request, string $clinicId): JsonResponse
    {
        $user = $this->user($request);
        /** @var 'CLINIC_LOCATION'|'SERVICE_MODE' $scopeType */
        $scopeType = (string) $request->validated('scope_type');
        $scopeId = strtolower((string) $request->validated('scope_id'));
        $this->scopeLocation($user, $clinicId, $scopeType, $scopeId);

        $saved = $this->policies->write($scopeType, $scopeId, $request->integer('expected_version'), $request->settings(), $clinicId, $user->id);

        return ApiResponse::success(new BookingPolicyResource($saved));
    }

    /**
     * Example amounts for a sample consultation fee.
     *
     * What a self-pay patient would pay at a location or service mode, with the saved settings or with the unsaved ones sent in
     * `settings`. Stores nothing; works while clinic booking settings are not switched on (`settings_enabled`).
     */
    public function example(BookingPolicyExampleRequest $request, string $clinicId, BookingTermsQuote $quote, BookableSlots $slots): JsonResponse
    {
        /** @var 'CLINIC_LOCATION'|'SERVICE_MODE' $scopeType */
        $scopeType = (string) $request->validated('scope_type');
        $scopeId = strtolower((string) $request->validated('scope_id'));
        $location = $this->scopeLocation($this->user($request), $clinicId, $scopeType, $scopeId);
        $proposed = $request->proposed();
        $rules = $this->policies->rulesOf($scopeType, $scopeId, $location, $proposed);
        // As the terms of a booking: a fee on top of the consultation fee cannot be charged yet (D-47 Q1).
        if ($rules['reservation_fee_deductible'] === false) {
            $rules['reservation_fee_type'] = null;
        }

        return ApiResponse::success(new BookingPolicyExampleResource([
            'scope_type' => $scopeType, 'scope_id' => $scopeId, 'source' => $proposed === null ? 'SAVED' : 'PROPOSED',
            'settings_enabled' => $slots->bookingSettingsEnabled(), 'currency' => 'PHP',
            'terms' => $quote->calculate($request->integer('consultation_fee'), false, $rules, $request->boolean('follow_up')),
        ]));
    }

    /**
     * The history of the booking settings.
     *
     * Every version, newest first: who changed which setting, and when. This is the clinic's view of its own changes.
     */
    public function history(Request $request, string $clinicId): JsonResponse
    {
        $locations = $this->access->locations($this->user($request), $clinicId);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->policies->history($locations, (int) ($data['per_page'] ?? 25));

        return ApiResponse::success(BookingPolicyVersionResource::collection($page->items()), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    /** The location of a scope the user may manage: 404 when it is not this clinic's, 403 outside the user's locations. */
    private function scopeLocation(User $user, string $clinicId, string $scopeType, string $scopeId): string
    {
        $locations = $this->access->locations($user, $clinicId);
        $location = $scopeType === 'CLINIC_LOCATION' ? $scopeId : $this->policies->locationOfMode($scopeId);
        abort_unless($location !== null && $this->policies->isClinicLocation($location, $clinicId), 404);
        if (! in_array($location, $locations, true)) {
            abort(403, 'You do not have access to this location.');
        }

        return $location;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
