<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\DTOs\HmoMatchCandidate;
use App\Modules\Hmo\Http\Requests\ListHmoPageRequest;
use App\Modules\Hmo\Http\Requests\SubmitHmoRequest;
use App\Modules\Hmo\Http\Resources\HmoSubmissionResource;
use App\Modules\Hmo\Services\HmoSubmissions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A patient's own HMO submissions (§13.5). Collapses onto an open submission with the same match key; never approved automatically. */
final class HmoSubmissionsController
{
    public function __construct(private readonly HmoSubmissions $submissions) {}

    /** Your own submissions, newest first, with your own text. */
    public function index(ListHmoPageRequest $request): JsonResponse
    {
        $page = $this->submissions->listOwn($this->user($request), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(HmoSubmissionResource::collection($page->items()), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /**
     * Submit an HMO name.
     *
     * A name that matches one verified organization exactly is not stored: the response is 200 with `outcome: MATCHED` and the organization.
     * Otherwise it becomes a submission (201), or joins the open one with the same normalized key (200, `created: false`); `candidates` are
     * suggestions to confirm. A pending submission is never shown as an accredited HMO. Needs an `Idempotency-Key`.
     * 409 `open_submission_limit` or `daily_submission_limit` past the per-account limits.
     */
    public function store(SubmitHmoRequest $request): JsonResponse
    {
        $out = $this->submissions->submit($this->user($request), (string) $request->validated('input'));
        $exact = $out['match']->exactCandidate();
        if ($exact !== null) {
            return ApiResponse::success(['outcome' => 'MATCHED', 'created' => false, 'hmo' => ['id' => $exact->hmoId, 'name' => $exact->name, 'regulator_not_listed' => $exact->regulatorNotListed], 'submission' => null, 'candidates' => []]);
        }
        $submission = $out['submission'];
        $own = (object) ['id' => $submission?->id, 'original_input' => trim((string) $request->validated('input')), 'status' => $submission?->status, 'resolved_hmo_id' => null, 'resolved_name' => null, 'created_at' => $submission?->created_at];

        // Two returns, so the contract describes the 200 and the 201.
        if ($out['created']) {
            return ApiResponse::success([
                'outcome' => 'SUBMITTED',
                'created' => true,
                'hmo' => null,
                'submission' => new HmoSubmissionResource($own),
                /** @var list<array{hmo_id: string, name: string, level: int, score: float, band: 'EXACT'|'STRONG'|'POSSIBLE'|'WEAK', reason: string, regulator_not_listed: bool}> */
                'candidates' => array_map(fn (HmoMatchCandidate $c) => $c->toArray(), $out['match']->candidates),
            ], status: 201);
        }

        return ApiResponse::success([
            'outcome' => 'SUBMITTED',
            'created' => false,
            'hmo' => null,
            'submission' => new HmoSubmissionResource($own),
            /** @var list<array{hmo_id: string, name: string, level: int, score: float, band: 'EXACT'|'STRONG'|'POSSIBLE'|'WEAK', reason: string, regulator_not_listed: bool}> */
            'candidates' => array_map(fn (HmoMatchCandidate $c) => $c->toArray(), $out['match']->candidates),
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
