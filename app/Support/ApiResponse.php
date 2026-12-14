<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * Builds standardized JSON response envelopes for API endpoints.
 */
class ApiResponse
{
    /**
     * Return a successful JSON envelope response.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public static function successResponse(mixed $data = null, ?array $meta = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'error' => null,
            'meta' => $meta,
        ], $status);
    }

    /**
     * Return an error JSON envelope response.
     */
    public static function errorResponse(string $message, int $status = 400, mixed $errors = null): JsonResponse
    {
        $payload = [
            'success' => false,
            'data' => null,
            'error' => $message,
            'meta' => null,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }
}
