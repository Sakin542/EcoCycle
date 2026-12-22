<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Recycling records module. Its route is registered so the API map is complete, but it
 * answers 501 Not Implemented until the module is built in a later step.
 */
class RecyclingRecordController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::notImplemented('Recycling records');
    }
}
