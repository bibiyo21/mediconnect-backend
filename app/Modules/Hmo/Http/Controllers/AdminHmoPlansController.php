<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\AddBenefitRequest;
use App\Modules\Hmo\Http\Requests\SavePlanRequest;
use App\Modules\Hmo\Http\Resources\HmoPlanResource;
use App\Modules\Hmo\Services\HmoDirectory;
use App\Modules\Hmo\Services\HmoPlans;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plans and benefits as administrators keep them (`hmos.verify`). Every change is audited. */
final class AdminHmoPlansController
{
    public function __construct(private readonly HmoPlans $plans, private readonly HmoDirectory $directory) {}

    /** Every plan of an organization, whatever its status. */
    public function index(string $id): JsonResponse
    {
        $this->directory->find($id);

        return ApiResponse::success(HmoPlanResource::collection($this->plans->forOrganizations([$id], false)[$id] ?? []));
    }

    /** Add a plan. 409 `plan_code_conflict`, `hmo_merged`. */
    public function store(SavePlanRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new HmoPlanResource($this->plans->create($this->user($request), $id, $request->validated())), message: 'The plan was added.', status: 201);
    }

    /** Change, verify or reject a plan. */
    public function update(SavePlanRequest $request, string $id, string $planId): JsonResponse
    {
        return ApiResponse::success(new HmoPlanResource($this->plans->update($this->user($request), $id, $planId, $request->validated())), message: 'The plan was updated.');
    }

    /** Add a benefit; you are recorded as its verifier. */
    public function addBenefit(AddBenefitRequest $request, string $id, string $planId): JsonResponse
    {
        /** @var array{benefit_type: string, description: string, limit_amount?: int|null, currency?: string|null, limit_count?: int|null, source_reference: string} $data */
        $data = $request->validated();

        return ApiResponse::success(new HmoPlanResource($this->plans->addBenefit($this->user($request), $id, $planId, $data)), message: 'The benefit was added.', status: 201);
    }

    public function removeBenefit(Request $request, string $id, string $planId, string $benefitId): JsonResponse
    {
        $this->plans->removeBenefit($this->user($request), $id, $planId, $benefitId);

        return ApiResponse::success(null, message: 'The benefit was removed.');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
