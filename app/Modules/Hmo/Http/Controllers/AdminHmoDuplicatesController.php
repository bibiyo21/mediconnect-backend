<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\ClassifyHmoDuplicateRequest;
use App\Modules\Hmo\Http\Requests\ListHmoPageRequest;
use App\Modules\Hmo\Http\Resources\HmoDuplicateResource;
use App\Modules\Hmo\Services\HmoDuplicates;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Duplicate candidates between organizations (`hmos.review_duplicates`). Classifying records a decision and never merges. */
final class AdminHmoDuplicatesController
{
    public function __construct(private readonly HmoDuplicates $duplicates) {}

    /** The queue, oldest first. `status` is OPEN (default), RESOLVED or DISMISSED. */
    public function index(ListHmoPageRequest $request): JsonResponse
    {
        $page = $this->duplicates->list((string) ($request->validated('status') ?? 'OPEN'), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(HmoDuplicateResource::collection($page->items()), meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    /** Decide a pair: SAME_ORGANIZATION, RELATED_BRAND, POSSIBLE_ALIAS or NOT_DUPLICATE. 409 `duplicate_already_reviewed` once decided. */
    public function classify(ClassifyHmoDuplicateRequest $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->duplicates->classify($user, $id, (string) $request->validated('relationship_type'), $request->validated('note'));

        return ApiResponse::success(message: 'The decision was recorded.');
    }
}
