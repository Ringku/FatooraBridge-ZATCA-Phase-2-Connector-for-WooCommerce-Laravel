<?php

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;

/**
 * Builds the response envelopes shared by the app and public APIs.
 */
final class ApiResponse
{
    public static function ok(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'success' => true,
            'data' => $data,
            'request_id' => Context::get('request_id'),
        ], $status);
    }

    /**
     * @param  array<int, array<string, mixed>>  $details
     * @param  array<string, string>  $headers
     */
    public static function error(string $code, string $message, int $status, array $details = [], array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
            ],
            'request_id' => Context::get('request_id'),
        ], $status, $headers);
    }
}
