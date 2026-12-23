<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\MergeHmoRequest;
use App\Modules\Hmo\Services\HmoMerger;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Merge one organization into another (`hmos.merge`, fresh step-up, Idempotency-Key). */
final class AdminHmoMergeController
{
    public function __construct(private readonly HmoMerger $merger) {}

    /**
     * Merge this organization (the source) into `destination_hmo_id`.
     *
     * One transaction under row locks: aliases, plans, services, memberships, acceptance, accreditations and submissions move to the
     * destination; the source stays as a MERGED row with a redirect, and the history records who and why. `moved_counts` lists rows moved; a
     * `skipped_*` count is a row that would have duplicated one at the destination and stays reachable through the redirect;
     * a `replaced_*` count is a destination row that was ended because the source held the same one verified, verified for longer, or (both
     * waiting) requested for longer. `lapsed_replaced_by_waiting_request` counts lapsed destination rows ended for a request that is still waiting:
     * nothing there is verified until it is reviewed. `replaced_by_waiting_request` is the part of the `replaced_*` counts whose
     * replacement is itself still waiting for review. 409 when either
     * organization is already merged (`source_already_merged`), the destination is not active, or two plans share a code (`plan_code_conflict`).
     */
    public function __invoke(MergeHmoRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $out = $this->merger->merge($user, $id, (string) $request->validated('destination_hmo_id'), (string) $request->validated('reason'));

        return ApiResponse::success([
            'merge_id' => $out['merge_id'],
            'source_hmo_id' => $out['source_hmo_id'],
            'destination_hmo_id' => $out['destination_hmo_id'],
            /** @var array<string, int> */
            'moved_counts' => $out['moved_counts'],
        ], message: 'The organizations were merged.');
    }
}
