<?php

namespace App\Http\Controllers\API\Concerns;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** The standard { data, meta: { pagination } } list envelope for a resource built per item. */
trait PaginatesResources
{
    /** @param callable(mixed): array<string, mixed> $present */
    protected function paginated(LengthAwarePaginator $page, Request $request, callable $present, string $message): JsonResponse
    {
        return ApiResponse::success(
            $page->getCollection()->map($present)->values(),
            $message,
            meta: ['pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ]],
        );
    }
}
