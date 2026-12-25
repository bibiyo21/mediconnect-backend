<?php

namespace App\Modules\Discovery\Http\Controllers;

use App\Modules\Discovery\Http\Requests\SearchClinicsRequest;
use App\Modules\Discovery\Http\Requests\SearchDoctorsRequest;
use App\Modules\Discovery\Http\Requests\SuggestHmosRequest;
use App\Modules\Discovery\Http\Requests\SuggestSpecialtiesRequest;
use App\Modules\Discovery\Http\Resources\ClinicSearchResultResource;
use App\Modules\Discovery\Http\Resources\DoctorSearchResultResource;
use App\Modules\Discovery\Http\Resources\HmoSuggestionResource;
use App\Modules\Discovery\Http\Resources\SpecialtySuggestionResource;
use App\Modules\Discovery\Services\DirectorySearch;
use App\Modules\Discovery\Services\DoctorSearch;
use App\Modules\Discovery\Services\SearchAnalytics;
use App\Modules\Hmo\Contracts\OwnPendingSubmissions;
use App\Modules\Users\Models\User;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Public search (architecture.md §12, increment 3.3). `meta` says how the
 * answer was produced: `degraded` means the PostgreSQL fallback answered
 * (no typo tolerance, facets or distance). Results are advisory (§11.6).
 */
final class SearchController
{
    public function doctors(SearchDoctorsRequest $request, DoctorSearch $search, SearchAnalytics $analytics): JsonResponse
    {
        $started = hrtime(true);
        $criteria = $request->safe()->except(['cursor']);
        $result = $search->search([...$criteria, 'page' => self::page($request->validated('cursor'))]);
        $analytics->record('doctors', $criteria, $result['found'], self::elapsed($started), $result['cache_hit'], $result['degraded']);

        return ApiResponse::success(DoctorSearchResultResource::collection($result['results']), meta: [
            ...self::meta($result, $started),
            // Sent as an object also when there are none, as published.
            /** @var array<string, array<string, int>> */
            'facets' => (object) $result['facets'],
        ]);
    }

    public function clinics(SearchClinicsRequest $request, DirectorySearch $search, SearchAnalytics $analytics): JsonResponse
    {
        $started = hrtime(true);
        $criteria = $request->safe()->except(['cursor']);
        $result = $search->clinics([...$criteria, 'page' => self::page($request->validated('cursor'))]);
        $analytics->record('clinics', $criteria, $result['found'], self::elapsed($started), $result['cache_hit'], $result['degraded']);

        return ApiResponse::success(ClinicSearchResultResource::collection($result['results']), meta: self::meta($result, $started));
    }

    public function specialties(SuggestSpecialtiesRequest $request, DirectorySearch $search): JsonResponse
    {
        $started = hrtime(true);
        $result = $search->specialties($request->validated('q'), (int) $request->validated('limit', 10));

        return ApiResponse::success(SpecialtySuggestionResource::collection($result['results']), meta: self::meta($result, $started));
    }

    /** HMO name autocomplete over verified organizations and aliases. To decide which organization a name is, use `/hmos/match`. */
    public function hmos(SuggestHmosRequest $request, DirectorySearch $search): JsonResponse
    {
        $started = hrtime(true);
        $result = $search->hmos($request->validated('q'), (int) $request->validated('limit', 10));

        return ApiResponse::success(HmoSuggestionResource::collection($result['results']), meta: self::meta($result, $started));
    }

    /**
     * The signed-in variant: the same suggestions, plus the caller's own HMO names still waiting for review (never anybody else's).
     * A pending name is not an organization and promises no accreditation.
     */
    public function hmosSignedIn(SuggestHmosRequest $request, DirectorySearch $search, OwnPendingSubmissions $submissions): JsonResponse
    {
        $started = hrtime(true);
        $limit = (int) $request->validated('limit', 10);
        $result = $search->hmos($request->validated('q'), $limit);
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success([
            'hmos' => HmoSuggestionResource::collection($result['results']),
            'pending_submissions' => $submissions->pendingFor((string) $user->id, trim((string) $request->validated('q')), $limit),
        ], meta: self::meta($result, $started));
    }

    /**
     * @param  array{found: int, page: int, per_page: int, degraded: bool, cache_hit: bool}  $result
     * @return array{found: int, next_cursor: string|null, took_ms: int, cache_hit: bool, degraded: bool}
     */
    private static function meta(array $result, int|float $started): array
    {
        $more = $result['found'] > $result['page'] * $result['per_page'];

        return [
            /** @var int */
            'found' => $result['found'],
            'next_cursor' => $more ? rtrim(strtr(base64_encode((string) json_encode(['p' => $result['page'] + 1])), '+/', '-_'), '=') : null,
            'took_ms' => self::elapsed($started),
            'cache_hit' => $result['cache_hit'],
            'degraded' => $result['degraded'],
        ];
    }

    private static function elapsed(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    private static function page(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 1;
        }
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
        $page = is_array($decoded) ? ($decoded['p'] ?? null) : null;
        if (! is_int($page) || $page < 1 || $page > 250) {
            throw ValidationException::withMessages(['cursor' => ['This cursor is not valid. Start the search again.']]);
        }

        return $page;
    }
}
