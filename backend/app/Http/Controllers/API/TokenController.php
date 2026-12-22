<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccessTokenResource;
use App\Http\Responses\ApiResponse;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own sessions (Sanctum tokens), one per device. */
class TokenController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success(
            AccessTokenResource::collection($this->auth->tokens($request->user()))->resolve($request),
            'Active sessions retrieved',
        );
    }

    public function destroy(Request $request, int $token): JsonResponse
    {
        $this->auth->revokeToken($request->user(), $token);

        return ApiResponse::success(null, 'Session revoked');
    }
}
