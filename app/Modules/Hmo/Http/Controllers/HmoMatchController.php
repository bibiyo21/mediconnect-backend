<?php

namespace App\Modules\Hmo\Http\Controllers;

use App\Modules\Hmo\DTOs\HmoMatchCandidate;
use App\Modules\Hmo\Http\Requests\MatchHmoRequest;
use App\Modules\Hmo\Services\HmoMatcher;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Which organization is this name? Suggestions only: a person confirms (§13.4). */
final class HmoMatchController
{
    public function __construct(private readonly HmoMatcher $matcher) {}

    /**
     * Match a typed HMO name.
     *
     * `outcome` is `EXACT` (levels 1 to 3 found one verified organization), `CANDIDATES` (suggestions to confirm: bands `STRONG` 0.90 and up,
     * `POSSIBLE` 0.75 to 0.89, `WEAK` 0.50 to 0.74) or `NO_MATCH` (level 5: submit it as a new HMO for review). Only active, verified organizations
     * are returned; an unverified one is never offered as accredited. Nothing is saved.
     * `regulator_not_listed`: the regulator's register does not list it, so show a warning; it cannot be used for a new visit.
     */
    public function __invoke(MatchHmoRequest $request): JsonResponse
    {
        $result = $this->matcher->match((string) $request->validated('input'));

        return ApiResponse::success([
            'normalized' => ['name' => $result->normalized->normalizedName, 'match_key' => $result->normalized->matchKey],
            'outcome' => $result->exact ? 'EXACT' : ($result->candidates === [] ? 'NO_MATCH' : 'CANDIDATES'),
            /** @var list<array{hmo_id: string, name: string, level: int, score: float, band: 'EXACT'|'STRONG'|'POSSIBLE'|'WEAK', reason: string, regulator_not_listed: bool}> */
            'candidates' => array_map(fn (HmoMatchCandidate $c) => $c->toArray(), $result->candidates),
        ]);
    }
}
