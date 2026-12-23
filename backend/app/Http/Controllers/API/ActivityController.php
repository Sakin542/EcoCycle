<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\ActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The signed-in user's activity timeline: pickups, waste reports and points. */
class ActivityController extends Controller
{
    public function __construct(private readonly ActivityService $activity) {}

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['nullable', Rule::in(ActivityService::TYPES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $page = $this->activity->paginate($request->user(), $v['type'] ?? null, $v['per_page'] ?? 20, (int) ($v['page'] ?? 1));

        return ApiResponse::success($page->getCollection(), 'Activity retrieved successfully', meta: [
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
