<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\ListVerifiedHmosRequest;
use App\Modules\Hmo\Http\Resources\HmoPlanResource;
use App\Modules\Hmo\Http\Resources\HmoResource;
use App\Modules\Hmo\Models\Hmo;
use App\Modules\Hmo\Services\HmoPlans;
use App\Modules\Hmo\Services\HmoRedirects;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/** Organizations for patients: active and verified only (D-29). An id merged away returns the organization it became, with `redirected_from`. */
final class HmoController
{
    public function __construct(private readonly HmoRedirects $redirects, private readonly HmoPlans $plans) {}

    /** Verified organizations, A to Z. */
    public function index(ListVerifiedHmosRequest $request): JsonResponse
    {
        $query = $this->listed()->orderBy('canonical_name')->orderBy('id');
        $q = $request->validated('q');
        if ($q !== null) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower((string) $q)).'%';
            $query->whereRaw('(lower(canonical_name) LIKE ? OR lower(legal_name) LIKE ?)', [$like, $like]);
        }
        $page = $query->paginate((int) ($request->validated('per_page') ?? 25));
        $plans = $request->validated('include') === 'plans' ? $this->plans->forOrganizations(array_values(array_map(fn (Hmo $h) => $h->id, $page->items())), true) : null;

        $rows = array_map(fn (Hmo $hmo): array => [
            ...(new HmoResource(['hmo' => $hmo, 'redirected_from' => null]))->toArray($request),
            ...($plans === null ? [] : ['plans' => HmoPlanResource::collection($plans[$hmo->id] ?? [])]),
        ], $page->items());

        return ApiResponse::success(
            /** @var list<array{id: string, name: string, organization_type: string, regulator_not_listed: bool, redirected_from: string|null, plans?: list<HmoPlanResource>}> */ $rows,
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        );
    }

    /** One verified organization. An unverified, inactive or unknown id is 404. */
    public function show(string $id): JsonResponse
    {
        [$hmo, $from] = $this->find($id);

        return ApiResponse::success(new HmoResource(['hmo' => $hmo, 'redirected_from' => $from]));
    }

    /** The verified, current plans of a verified organization. */
    public function plans(string $id): JsonResponse
    {
        [$hmo] = $this->find($id);

        return ApiResponse::success(HmoPlanResource::collection($this->plans->forOrganizations([$hmo->id], true)[$hmo->id] ?? []));
    }

    /** @return array{0: Hmo, 1: string|null} */
    private function find(string $id): array
    {
        $resolved = $this->redirects->resolve($id);
        $hmo = $this->listed()->whereKey($resolved['id'])->first();
        abort_if($hmo === null, 404, 'The organization was not found.');

        return [$hmo, $resolved['redirected_from']];
    }

    /** @return Builder<Hmo> */
    private function listed(): Builder
    {
        return Hmo::query()->where('status', 'ACTIVE')->where('is_active', true)->where('verification_status', 'VERIFIED');
    }
}
