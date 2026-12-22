<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Builds every API response in one envelope:
 * { "success": bool, "message": string, "data": mixed, "meta": object|null }
 * Errors replace "data"/"meta" with "errors" (field => [messages]) when relevant.
 */
final class ApiResponse
{
    public static function success(
        mixed $data = null,
        string $message = 'Request completed successfully',
        int $status = 200,
        ?array $meta = null,
    ): JsonResponse {
        if ($data instanceof JsonResource) {
            $data = $data->resolve(request());
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
        ], $status);
    }

    /**
     * @param  class-string<JsonResource>  $resource
     */
    public static function paginated(
        LengthAwarePaginator $paginator,
        string $resource,
        string $message = 'Data retrieved successfully',
    ): JsonResponse {
        return self::success(
            $resource::collection($paginator->getCollection())->resolve(request()),
            $message,
            200,
            [
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ],
        );
    }

    /** For modules whose routes exist but are built in a later step. */
    public static function notImplemented(string $module): JsonResponse
    {
        return self::error("The {$module} module is not available yet. It is planned for a future release.", 501);
    }

    /**
     * @param  array<string, list<string>>|null  $errors
     */
    public static function error(string $message, int $status, ?array $errors = null): JsonResponse
    {
        $body = ['success' => false, 'message' => $message];

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
