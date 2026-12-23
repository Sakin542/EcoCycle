<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\UserImpactService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's environmental impact, with the community's month for context. */
class ImpactController extends Controller
{
    public function __construct(private readonly UserImpactService $impact) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->impact->impact($request->user()), 'Your impact retrieved successfully');
    }
}
