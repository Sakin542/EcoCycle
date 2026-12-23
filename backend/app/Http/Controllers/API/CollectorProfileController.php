<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Collector\UpdateOwnCollectorRequest;
use App\Http\Resources\CollectorResource;
use App\Http\Responses\ApiResponse;
use App\Models\Collector;
use App\Services\CollectorService;
use App\Services\CollectorStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /collector/profile and /collector/stats (STEP 11): the signed-in collector's own profile and numbers. */
class CollectorProfileController extends Controller
{
    public const NO_PROFILE = 'Your account has no collector profile yet. Ask an administrator to register you as a collector.';

    public function __construct(private readonly CollectorService $collectors) {}

    public function show(Request $request): JsonResponse
    {
        $collector = $this->own($request);

        return $collector
            ? ApiResponse::success((new CollectorResource($this->collectors->loadDetail($collector)))->forSelf(), 'Collector profile retrieved successfully')
            : ApiResponse::error(self::NO_PROFILE, 404);
    }

    public function update(UpdateOwnCollectorRequest $request): JsonResponse
    {
        $collector = $this->own($request);
        if (! $collector) {
            return ApiResponse::error(self::NO_PROFILE, 404);
        }

        $updated = $this->collectors->updateOwn($collector, $request->validated());

        return ApiResponse::success((new CollectorResource($this->collectors->loadDetail($updated)))->forSelf(), 'Profile updated');
    }

    public function stats(Request $request, CollectorStatsService $stats): JsonResponse
    {
        $collector = $this->own($request);
        if (! $collector) {
            return ApiResponse::error(self::NO_PROFILE, 404);
        }
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return ApiResponse::success($stats->forCollector($collector, $stats->date($date)), 'Your collection statistics retrieved successfully');
    }

    private function own(Request $request): ?Collector
    {
        return $request->user()->collector()->first();
    }
}
