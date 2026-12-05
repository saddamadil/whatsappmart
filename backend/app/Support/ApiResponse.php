<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/** Consistent JSON envelope: {"data": ..., "meta": ...} on success, {"message": ..., "errors": ...} on failure. */
final class ApiResponse
{
    public static function ok(mixed $data = null, array $meta = [], int $status = 200): JsonResponse
    {
        $body = ['data' => $data];
        if ($meta !== []) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    public static function error(string $message, int $status, array $errors = []): JsonResponse
    {
        $body = ['message' => $message];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
