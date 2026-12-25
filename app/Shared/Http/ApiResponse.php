<?php

namespace App\Shared\Http;

use App\Shared\Enums\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;

/**
 * The response envelope from CLAUDE.md §23 / api-specification.md §1.2.
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(mixed $data = null, array $meta = [], ?string $message = null, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'success' => true,
            'data' => $data ?? (object) [],
            'meta' => $meta === [] ? (object) [] : $meta,
            'message' => $message,
        ], $status);
    }

    /**
     * A success with nothing to say but the message: `data` and `meta` are `{}`. The same bytes as success() without data; its own method
     * so the published contract says `data` is an object (Scramble types an omitted argument as a string).
     */
    public static function done(?string $message = null): JsonResponse
    {
        return new JsonResponse(['success' => true, 'data' => new \stdClass, 'meta' => new \stdClass, 'message' => $message]);
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, string>  $headers
     * @param  string|null  $reasonCode  a finer machine-readable reason inside the error code (for example `no_assignment`); omitted when null
     */
    public static function error(ErrorCode $code, ?string $message = null, array $errors = [], array $headers = [], ?string $reasonCode = null): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => $message ?? $code->defaultMessage(),
            'errors' => $errors === [] ? (object) [] : $errors,
            'code' => $code->value,
            ...($reasonCode === null ? [] : ['reason_code' => $reasonCode]),
            'request_id' => Context::get('request_id'),
        ], $code->httpStatus(), $headers);
    }
}
