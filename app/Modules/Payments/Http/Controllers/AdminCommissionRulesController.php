<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Requests\CreateCommissionRuleRequest;
use App\Modules\Payments\Http\Requests\ListCommissionRulesRequest;
use App\Modules\Payments\Http\Resources\CommissionRuleResource;
use App\Modules\Payments\Services\CommissionRuleAdmin;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * The platform commission rate (D-21). Finance and Super Admin (`payments.commission.manage`) read the history and schedule a new rate.
 * A change needs a fresh step-up and an Idempotency-Key, starts at least 24 hours from now, and never touches a payment already captured.
 */
final class AdminCommissionRulesController
{
    public function __construct(private readonly CommissionRuleAdmin $rules) {}

    /** List the platform commission rules, newest first, each marked ACTIVE, SCHEDULED or ENDED. */
    public function index(ListCommissionRulesRequest $request): JsonResponse
    {
        $page = $this->rules->history((int) ($request->validated('per_page') ?? 25));
        $now = CarbonImmutable::now();

        $rows = array_map(fn (object $rule) => new CommissionRuleResource($rule, $this->rules->status($rule, $now)), $page->items());

        return ApiResponse::success(
            /** @var list<CommissionRuleResource> */ $rows,
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /**
     * Schedule a new platform commission rate.
     *
     * Needs `payments.commission.manage`, a fresh step-up and an `Idempotency-Key`. `bps` is 0 to 10000; above 3000 also send `confirm_high: true`.
     * `effective_from` must be at least 24 hours from now (never retroactive). Payments already captured keep the rate they were charged. The rule
     * it follows is ended where it starts; history is never edited. 409 `not_after_latest_rule` when a rule already starts at or after that time.
     */
    public function store(CreateCommissionRuleRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $rule = $this->rules->create(
            (int) $request->validated('bps'), $request->effectiveFrom(), (string) $request->validated('reason'),
            $request->validated('confirm_high') === true, $user,
        );

        return ApiResponse::success(new CommissionRuleResource($rule, $this->rules->status($rule, CarbonImmutable::now())), status: 201);
    }
}
