<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\AddHmoAliasRequest;
use App\Modules\Hmo\Http\Requests\CreateHmoRequest;
use App\Modules\Hmo\Http\Requests\ListHmoPageRequest;
use App\Modules\Hmo\Http\Requests\UpdateHmoRequest;
use App\Modules\Hmo\Http\Resources\AdminHmoResource;
use App\Modules\Hmo\Services\HmoDirectory;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The canonical HMO directory for administrators (`hmos.verify`; aliases `hmos.manage_aliases`). Every change is audited. */
final class AdminHmosController
{
    public function __construct(private readonly HmoDirectory $directory) {}

    /** List organizations of any status, A to Z. Filter by `status`, `verification_status` and `q`. */
    public function index(ListHmoPageRequest $request): JsonResponse
    {
        $page = $this->directory->list($request->validated(), (int) ($request->validated('per_page') ?? 25));

        return ApiResponse::success(AdminHmoResource::collection($page->items()), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(new AdminHmoResource($this->directory->find($id)));
    }

    /** Create an organization. UNVERIFIED unless `verify` is true (which needs `source_reference`). Similar names are queued as duplicate candidates, never merged. */
    public function store(CreateHmoRequest $request): JsonResponse
    {
        $hmo = $this->directory->create($this->user($request), $request->organization(), (bool) $request->validated('verify', false));

        return ApiResponse::success(new AdminHmoResource($hmo), message: 'The organization was created.', status: 201);
    }

    /** Edit, verify, reject or deactivate an organization. A merged organization answers 409 `hmo_merged`. */
    public function update(UpdateHmoRequest $request, string $id): JsonResponse
    {
        return ApiResponse::success(new AdminHmoResource($this->directory->update($this->user($request), $id, $request->validated())), message: 'The organization was updated.');
    }

    /** Add a verified alias. 409 `alias_conflict` when another organization holds it, `alias_names_another_hmo` when it is another organization's name. */
    public function addAlias(AddHmoAliasRequest $request, string $id): JsonResponse
    {
        /** @var array{alias_name: string, alias_type: string, source_reference?: string|null} $data */
        $data = $request->validated();
        $aliasId = $this->directory->addAlias($this->user($request), $id, $data);

        return ApiResponse::success(['id' => $aliasId, 'hmo_id' => $id], message: 'The alias was added.', status: 201);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
