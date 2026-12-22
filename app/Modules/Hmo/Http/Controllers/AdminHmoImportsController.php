<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Requests\DecideHmoImportRecordRequest;
use App\Modules\Hmo\Http\Requests\ListHmoImportRecordsRequest;
use App\Modules\Hmo\Http\Requests\ListHmoImportRequest;
use App\Modules\Hmo\Http\Requests\StartHmoImportRequest;
use App\Modules\Hmo\Http\Resources\HmoImportBatchResource;
use App\Modules\Hmo\Http\Resources\HmoImportRecordResource;
use App\Modules\Hmo\Services\HmoImports;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** Official register import (`hmos.import`). Upload stages a diff; only a reviewed and applied import changes the directory. */
final class AdminHmoImportsController
{
    public function __construct(private readonly HmoImports $imports) {}

    /** Past and open imports, newest first. */
    public function index(ListHmoImportRequest $request): JsonResponse
    {
        $page = $this->imports->list((int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(HmoImportBatchResource::collection($page->items()), meta: $this->meta($page));
    }

    /**
     * Upload the register as a CSV (multipart) and stage its diff. 201 for a new batch; the same file again answers 200 with the existing batch.
     * 409 `import_date_differs` when it was uploaded with another date.
     * 422 for a file that is not the template or fails the malware scan, 503 when it cannot be scanned.
     */
    public function store(StartHmoImportRequest $request): JsonResponse
    {
        $result = $this->imports->start($this->user($request), (string) $request->upload()->getContent(), (string) $request->validated('publication_date'));

        if ($result['created']) {
            return ApiResponse::success(new HmoImportBatchResource($result['batch']), message: 'The file was staged for review.', status: 201);
        }

        return ApiResponse::success(new HmoImportBatchResource($result['batch']), message: 'This file was already uploaded.');
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(new HmoImportBatchResource($this->imports->find($id)));
    }

    /** The staged rows beside the current directory values. Filter by `diff_type` and `review_decision`. */
    public function records(ListHmoImportRecordsRequest $request, string $id): JsonResponse
    {
        $page = $this->imports->records($id, $request->validated(), (int) ($request->validated('per_page') ?? 25), (int) ($request->validated('page') ?? 1));

        return ApiResponse::success(HmoImportRecordResource::collection($page->items()), meta: $this->meta($page));
    }

    /** APPROVE, REJECT or DEFER one NEW, CHANGED or REMOVED row. 409 `import_closed`, `nothing_to_decide`, `record_invalid`, `organization_changed`. */
    public function decide(DecideHmoImportRecordRequest $request, string $id, string $recordId): JsonResponse
    {
        $record = $this->imports->decide($this->user($request), $id, $recordId, (string) $request->validated('decision'), $request->validated('organization_version'));

        return ApiResponse::success(new HmoImportRecordResource($record), message: 'The decision was recorded.');
    }

    /** Write the approved rows (step-up). 409 `review_incomplete`, `import_stale`, `import_outdated`, `import_closed`. */
    public function apply(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success(new HmoImportBatchResource($this->imports->apply($this->user($request), $id)), message: 'The import was applied.');
    }

    public function abandon(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success(new HmoImportBatchResource($this->imports->abandon($this->user($request), $id)), message: 'The import was abandoned.');
    }

    /**
     * @param  LengthAwarePaginator<int, \stdClass>  $page
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    private function meta(LengthAwarePaginator $page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
