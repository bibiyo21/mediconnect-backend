<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\Http\Resources\HmoResource;
use App\Modules\Hmo\Models\Hmo;
use App\Modules\Hmo\Services\HmoRedirects;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** One organization for patients: active and verified only (D-29). An id merged away returns the organization it became, with `redirected_from`. */
final class HmoController
{
    public function __construct(private readonly HmoRedirects $redirects) {}

    /** One verified organization. An unverified, inactive or unknown id is 404. */
    public function show(string $id): JsonResponse
    {
        $resolved = $this->redirects->resolve($id);
        $hmo = Hmo::query()->whereKey($resolved['id'])->where('status', 'ACTIVE')->where('is_active', true)->where('verification_status', 'VERIFIED')->first();
        abort_if($hmo === null, 404, 'The organization was not found.');

        return ApiResponse::success(new HmoResource(['hmo' => $hmo, 'redirected_from' => $resolved['redirected_from']]));
    }
}
